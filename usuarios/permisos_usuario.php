<?php
// usuarios/permisos_usuario.php - Permisos de UN usuario sobre los de su rol, sin modificar el rol general.
// GET ?id=N: permisos del rol, ajustes del usuario y permisos efectivos.
// POST {id, permisos: {modulo: [acciones]}}: guarda la matriz efectiva deseada; se almacenan solo las diferencias con el rol.
// POST {id, restablecer: 1}: elimina los ajustes y el usuario vuelve a tener exactamente los permisos de su rol.
require_once __DIR__ . '/../config/conexion.php';
require_auth();
$catalogo = rbac_modulos();

/** Permisos del rol como ['modulo' => ['accion', ...]]. */
function permisos_rol(mysqli $conn, string $rol): array {
    $out = [];
    foreach (db_all($conn, 'SELECT p.modulo, p.accion FROM rol_permisos p JOIN roles r ON r.id = p.rol_id WHERE r.codigo = ?', 's', [$rol]) as $p) {
        $out[$p['modulo']][] = $p['accion'];
    }
    return $out;
}

/** Valida que la cuenta admita permisos personalizados. */
function usuario_editable(mysqli $conn, int $id): array {
    $u = db_one($conn, 'SELECT u.id, u.nombre, u.usuario, u.rol, r.nombre AS rol_nombre, r.activo AS rol_activo
        FROM usuarios u LEFT JOIN roles r ON r.codigo = u.rol WHERE u.id = ?', 'i', [$id]);
    if (!$u) throw new InvalidArgumentException('Usuario no encontrado.');
    if (rbac_es_admin($u['rol'])) throw new InvalidArgumentException('Un administrador siempre tiene todos los permisos; no se personalizan.');
    if ($u['rol'] === 'cliente') throw new InvalidArgumentException('Un usuario Cliente solo accede al portal con sus propios datos; no se personalizan sus permisos.');
    return $u;
}

try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $u = usuario_editable($conn, (int)($_GET['id'] ?? 0));
        $ajustes = rbac_ajustes_usuario($conn, (int)$u['id']);
        $efectivos = [];
        foreach (rbac_cargar_permisos($conn, $u['rol'], (int)$u['id']) as $m => $accs) $efectivos[$m] = array_keys($accs);
        json_response(['success' => true, 'usuario' => $u, 'rol' => permisos_rol($conn, $u['rol']), 'ajustes' => $ajustes,
            'efectivos' => $efectivos, 'modulos' => $catalogo, 'acciones' => RBAC_ACCIONES, 'csrf_token' => csrf_token()]);
    }

    require_method('POST');
    $data = get_request_data();
    $id = (int)($data['id'] ?? 0);
    mysqli_begin_transaction($conn);
    $u = usuario_editable($conn, $id);
    db_one($conn, 'SELECT id FROM usuarios WHERE id = ? FOR UPDATE', 'i', [$id]);
    if ($id === (int)$_SESSION['user_id'] && !rbac_es_admin()) throw new InvalidArgumentException('No puede modificar sus propios permisos.');
    $antes = rbac_ajustes_usuario($conn, $id);

    $filas = [];
    if (empty($data['restablecer'])) {
        $matriz = $data['permisos'] ?? [];
        if (!is_array($matriz)) throw new InvalidArgumentException('Permisos no válidos.');
        $deseados = [];
        foreach ($matriz as $modulo => $acciones) {
            if (!isset($catalogo[$modulo]) || $modulo === 'portal' || !is_array($acciones)) throw new InvalidArgumentException('La matriz contiene módulos no válidos.');
            foreach ($acciones as $accion) {
                if (!in_array($accion, $catalogo[$modulo]['acciones'], true)) throw new InvalidArgumentException("La acción $accion no aplica al módulo $modulo.");
                $deseados["$modulo|$accion"] = true;
            }
            // Cualquier acción sobre un módulo implica poder verlo.
            if ($acciones && in_array('ver', $catalogo[$modulo]['acciones'], true)) $deseados["$modulo|ver"] = true;
        }
        $delRol = [];
        foreach (permisos_rol($conn, $u['rol']) as $m => $accs) foreach ($accs as $a) $delRol["$m|$a"] = true;
        foreach (array_diff_key($deseados, $delRol) as $k => $_) $filas[] = [...explode('|', $k), 'agregar'];
        foreach (array_diff_key($delRol, $deseados) as $k => $_) $filas[] = [...explode('|', $k), 'quitar'];
    }

    db_query($conn, 'DELETE FROM usuario_permisos WHERE usuario_id = ?', 'i', [$id]);
    foreach ($filas as [$modulo, $accion, $tipo]) {
        db_query($conn, 'INSERT INTO usuario_permisos (usuario_id, modulo, accion, tipo) VALUES (?, ?, ?, ?)', 'isss', [$id, $modulo, $accion, $tipo]);
    }
    auditar(empty($data['restablecer']) ? 'editar_permisos' : 'restablecer_permisos', 'usuarios', $id, ['ajustes' => $antes], ['ajustes' => $filas]);
    mysqli_commit($conn);
    json_response(['success' => true, 'ajustes' => count($filas)]);
} catch (InvalidArgumentException $e) {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') mysqli_rollback($conn);
    json_response(['success' => false, 'error' => $e->getMessage()], 422);
}
