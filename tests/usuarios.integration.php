<?php
// tests/usuarios.integration.php - Pruebas de integración de la administración de usuarios y roles.
// Cubre todo lo que puede hacer un administrador: crear, editar, restablecer contraseña, desactivar,
// desbloquear y eliminar cuentas; crear, editar, desactivar y eliminar roles; y las protecciones.
//
// NO ejecutar contra la base de producción: crea y elimina usuarios y roles de prueba.
// Uso (con una copia de la base):
//   VADEXSA_DB_NAME=transporte_db_prueba php -S 127.0.0.1:8099 -t .
//   php tests/usuarios.integration.php http://127.0.0.1:8099 <usuario_admin> <clave_admin>
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$base = rtrim($argv[1] ?? 'http://127.0.0.1:8099', '/');
$adminUser = $argv[2] ?? 'admin';
$adminPass = $argv[3] ?? 'admin123';

final class Cliente {
    private string $jar;
    public string $csrf = '';
    public function __construct(private string $base) { $this->jar = tempnam(sys_get_temp_dir(), 'vdx'); }
    public function req(string $method, string $path, ?array $body = null, bool $csrf = true): array {
        $ch = curl_init($this->base . '/' . ltrim($path, '/'));
        $headers = ['Accept: application/json'];
        if ($csrf && $this->csrf) $headers[] = 'X-CSRF-Token: ' . $this->csrf;
        if ($body !== null) { $headers[] = 'Content-Type: application/json'; curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body)); }
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar, CURLOPT_TIMEOUT => 60]);
        $raw = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $json = json_decode((string)$raw, true);
        if (!is_array($json)) $json = ['_raw' => substr((string)$raw, 0, 500)];
        if (!empty($json['csrf_token'])) $this->csrf = $json['csrf_token'];
        return [$status, $json];
    }
    public function login(string $u, string $p): array {
        $this->req('GET', 'login/validar.php?action=me');
        return $this->req('POST', 'login/validar.php', ['usuario' => $u, 'password' => $p]);
    }
}

$ok = 0; $fail = 0;
function check(string $nombre, bool $cond, $detalle = null): void {
    global $ok, $fail;
    if ($cond) { $ok++; echo "  ✔ $nombre\n"; }
    else { $fail++; echo "  ✘ $nombre\n"; if ($detalle !== null) echo '      ' . substr(json_encode($detalle, JSON_UNESCAPED_UNICODE), 0, 600) . "\n"; }
}
function buscar(Cliente $c, string $usuario): ?array {
    [, $r] = $c->req('GET', 'usuarios/index.php');
    foreach ($r['data'] ?? [] as $u) if ($u['usuario'] === $usuario) return $u;
    return null;
}
/** Simula el formulario del navegador al editar (mismos campos que envía gestion.js). */
function formEdicion(array $u, array $cambios = []): array {
    return array_merge(['id' => (string)$u['id'], 'nombre' => $u['nombre'], 'usuario' => $u['usuario'], 'password' => '',
        'rol' => $u['rol'], 'cliente_id' => (string)($u['cliente_id'] ?? ''), 'estado' => $u['estado'], 'debe_cambiar_password' => 1], $cambios);
}

$uid = substr((string)time(), -6);
$admin = new Cliente($base);
[$s, $r] = $admin->login($adminUser, $adminPass);
check('Login de administrador', $s === 200 && !empty($r['success']), $r);
if ($s !== 200) { echo "No se pudo iniciar sesión; se detienen las pruebas.\n"; exit(1); }
$adminId = (int)$r['user']['id'];

echo "== Listado ==\n";
[$s, $r] = $admin->req('GET', 'usuarios/index.php');
check('Listar usuarios, roles y clientes', $s === 200 && isset($r['data'], $r['roles'], $r['clientes']), $r);
$clienteId = (int)($r['clientes'][0]['id'] ?? 0);
[$s, $r] = $admin->req('GET', 'usuarios/roles.php');
check('Listar roles con matriz y catálogo', $s === 200 && isset($r['roles'], $r['modulos']['usuarios']), $r);
check('El catálogo incluye la acción «anular» (eliminar) en Usuarios', in_array('anular', $r['modulos']['usuarios']['acciones'] ?? [], true), $r['modulos']['usuarios'] ?? null);

echo "== Crear usuarios ==\n";
$uOper = "oper$uid";
[$s, $r] = $admin->req('POST', 'usuarios/gestionar.php', ['nombre' => 'Operador Prueba', 'usuario' => $uOper, 'password' => 'Operador2026x', 'rol' => 'operaciones', 'estado' => 'activo']);
check('Crear usuario Operaciones', $s === 200 && !empty($r['id']), $r);
$operId = (int)($r['id'] ?? 0);
check('La cuenta nueva debe cambiar la contraseña', (int)(buscar($admin, $uOper)['debe_cambiar_password'] ?? 0) === 1);
foreach (['gerencia', 'contabilidad'] as $rol) {
    [$s, $r] = $admin->req('POST', 'usuarios/gestionar.php', ['nombre' => "Prueba $rol", 'usuario' => "$rol$uid", 'password' => 'ClaveBuena2026', 'rol' => $rol, 'estado' => 'activo']);
    check("Crear usuario $rol", $s === 200, $r);
}
[$s, $r] = $admin->req('POST', 'usuarios/gestionar.php', ['nombre' => 'Portal', 'usuario' => "portal$uid", 'password' => 'PortalCli2026', 'rol' => 'cliente', 'cliente_id' => $clienteId, 'estado' => 'activo']);
check('Crear usuario Cliente vinculado', $s === 200, $r);
$portalId = (int)($r['id'] ?? 0);
[$s, $r] = $admin->req('POST', 'usuarios/gestionar.php', ['nombre' => 'Admin 2', 'usuario' => "adm$uid", 'password' => 'AdminDos2026x', 'rol' => 'administrador', 'estado' => 'activo']);
check('Crear segundo administrador', $s === 200, $r);
$admin2Id = (int)($r['id'] ?? 0);

$casos = [
    'Usuario duplicado' => ['nombre' => 'Dup', 'usuario' => $uOper, 'password' => 'Duplicado2026', 'rol' => 'operaciones'],
    'Contraseña corta' => ['nombre' => 'Débil', 'usuario' => "debil$uid", 'password' => 'abc123', 'rol' => 'operaciones'],
    'Contraseña sin números' => ['nombre' => 'Débil', 'usuario' => "debil$uid", 'password' => 'soloLetrasAqui', 'rol' => 'operaciones'],
    'Contraseña que contiene el usuario' => ['nombre' => 'Débil', 'usuario' => "debil$uid", 'password' => "x1debil$uid", 'rol' => 'operaciones'],
    'Contraseña común' => ['nombre' => 'Débil', 'usuario' => "debil$uid", 'password' => 'password123', 'rol' => 'operaciones'],
    'Nombre vacío' => ['nombre' => '  ', 'usuario' => "vacio$uid", 'password' => 'ClaveBuena2026', 'rol' => 'operaciones'],
    'Usuario con espacios' => ['nombre' => 'X', 'usuario' => 'con espacio', 'password' => 'ClaveBuena2026', 'rol' => 'operaciones'],
    'Rol inexistente' => ['nombre' => 'X', 'usuario' => "rolx$uid", 'password' => 'ClaveBuena2026', 'rol' => 'superusuario'],
    'Cliente sin vincular' => ['nombre' => 'X', 'usuario' => "clix$uid", 'password' => 'ClaveBuena2026', 'rol' => 'cliente'],
    'Estado inválido' => ['nombre' => 'X', 'usuario' => "estx$uid", 'password' => 'ClaveBuena2026', 'rol' => 'operaciones', 'estado' => 'borrado'],
];
foreach ($casos as $nombre => $body) {
    [$s, $r] = $admin->req('POST', 'usuarios/gestionar.php', $body);
    check("Rechaza: $nombre (422)", $s === 422 && !empty($r['error']), [$s, $r]);
}
[$s, $r] = $admin->req('POST', 'usuarios/gestionar.php', ['nombre' => 'Sin CSRF', 'usuario' => "csrf$uid", 'password' => 'ClaveBuena2026', 'rol' => 'operaciones'], false);
check('Rechaza crear sin token CSRF (403)', $s === 403, $r);

echo "== Editar usuarios ==\n";
$u = buscar($admin, $uOper);
foreach ([buscar($admin, $adminUser), $u, buscar($admin, "portal$uid")] as $x) {
    [$s, $r] = $admin->req('POST', 'usuarios/gestionar.php', formEdicion($x));
    check("Editar «{$x['usuario']}» sin cambiar contraseña (como el formulario)", $s === 200, [$s, $r]);
}
[$s, $r] = $admin->req('POST', 'usuarios/gestionar.php', formEdicion($u, ['nombre' => 'Operador Renombrado', 'rol' => 'contabilidad']));
check('Cambiar nombre y rol', $s === 200 && ($x = buscar($admin, $uOper)) && $x['nombre'] === 'Operador Renombrado' && $x['rol'] === 'contabilidad', [$s, $r]);
[$s, $r] = $admin->req('POST', 'usuarios/gestionar.php', formEdicion($u, ['rol' => 'operaciones', 'usuario' => "gerencia$uid"]));
check('Rechaza renombrar a un usuario existente (422)', $s === 422, [$s, $r]);
[$s, $r] = $admin->req('POST', 'usuarios/gestionar.php', formEdicion($u, ['rol' => 'operaciones', 'password' => 'corta1']));
check('Rechaza restablecer con contraseña débil (422)', $s === 422, [$s, $r]);
[$s, $r] = $admin->req('POST', 'usuarios/gestionar.php', formEdicion($u, ['rol' => 'operaciones', 'password' => 'NuevaClave2026', 'debe_cambiar_password' => 0]));
check('Restablecer contraseña sin exigir cambio', $s === 200 && (int)buscar($admin, $uOper)['debe_cambiar_password'] === 0, [$s, $r]);
$oper = new Cliente($base);
[$s, $r] = $oper->login($uOper, 'NuevaClave2026');
check('El usuario entra con la contraseña restablecida', $s === 200, $r);
[$s] = $oper->req('GET', 'servicios/index.php');
check('Operaciones accede a servicios', $s === 200);
[$s] = $oper->req('GET', 'auditoria/index.php');
check('Operaciones no accede a auditoría (403)', $s === 403);
[$s] = $oper->req('GET', 'usuarios/index.php');
check('Operaciones no ve usuarios (403)', $s === 403);
[$s] = $oper->req('POST', 'usuarios/gestionar.php', ['nombre' => 'Hack', 'usuario' => "hack$uid", 'password' => 'Hacker2026xx', 'rol' => 'administrador']);
check('Operaciones no crea usuarios (403)', $s === 403);
[$s] = $oper->req('POST', 'usuarios/eliminar.php', ['id' => $admin2Id]);
check('Operaciones no elimina usuarios (403)', $s === 403);
[$s, $r] = $admin->req('POST', 'usuarios/gestionar.php', formEdicion(buscar($admin, $uOper), ['password' => 'OtraClave2026']));
check('Restablecer contraseña exigiendo cambio', $s === 200 && (int)buscar($admin, $uOper)['debe_cambiar_password'] === 1, [$s, $r]);

echo "== Desactivar, bloquear y desbloquear ==\n";
[$s] = $admin->req('POST', 'usuarios/gestionar.php', formEdicion(buscar($admin, $uOper), ['estado' => 'inactivo']));
check('Desactivar cuenta', $s === 200);
[$s] = $oper->req('GET', 'servicios/index.php');
check('La sesión abierta de la cuenta desactivada queda revocada (401/403)', in_array($s, [401, 403], true), $s);
[$s] = (new Cliente($base))->login($uOper, 'OtraClave2026');
check('La cuenta desactivada no puede iniciar sesión', $s !== 200, $s);
[$s] = $admin->req('POST', 'usuarios/gestionar.php', formEdicion(buscar($admin, $uOper), ['estado' => 'activo']));
check('Reactivar cuenta', $s === 200);
$intruso = new Cliente($base);
for ($i = 0; $i < 6; $i++) $intruso->login($uOper, 'ClaveIncorrecta1');
check('Tras varios intentos fallidos la cuenta queda bloqueada', (int)(buscar($admin, $uOper)['bloqueado'] ?? 0) === 1, buscar($admin, $uOper));
[$s] = $admin->req('POST', 'usuarios/gestionar.php', formEdicion(buscar($admin, $uOper), ['desbloquear' => '1']));
check('Desbloquear cuenta', $s === 200 && (int)buscar($admin, $uOper)['bloqueado'] === 0);
[$s] = (new Cliente($base))->login($uOper, 'OtraClave2026');
check('La cuenta desbloqueada vuelve a entrar', $s === 200, $s);

echo "== Protecciones de la propia cuenta y del último administrador ==\n";
$yo = buscar($admin, $adminUser);
[$s, $r] = $admin->req('POST', 'usuarios/gestionar.php', formEdicion($yo, ['rol' => 'gerencia']));
check('No puede cambiar su propio rol (422)', $s === 422, [$s, $r]);
[$s, $r] = $admin->req('POST', 'usuarios/gestionar.php', formEdicion($yo, ['estado' => 'inactivo']));
check('No puede desactivarse a sí mismo (422)', $s === 422, [$s, $r]);
[$s, $r] = $admin->req('POST', 'usuarios/eliminar.php', ['id' => $adminId]);
check('No puede eliminar su propia cuenta (422)', $s === 422, [$s, $r]);
[$s, $r] = $admin->req('POST', 'usuarios/eliminar.php', ['id' => 999999999]);
check('Eliminar un usuario inexistente responde 422', $s === 422, [$s, $r]);

echo "== Roles y permisos ==\n";
$nombreRol = "Despacho $uid";
[$s, $r] = $admin->req('POST', 'usuarios/roles.php', ['nombre' => $nombreRol, 'descripcion' => 'Rol de prueba', 'activo' => 1,
    'permisos' => ['servicios' => ['ver', 'crear'], 'programacion' => ['ver']]]);
check('Crear rol personalizado', $s === 200 && !empty($r['id']), $r);
$rolId = (int)($r['id'] ?? 0);
[, $r] = $admin->req('GET', 'usuarios/roles.php');
$rol = array_values(array_filter($r['roles'], fn($x) => (int)$x['id'] === $rolId))[0] ?? null;
check('El rol tiene la matriz guardada', $rol && ($rol['permisos']['servicios'] ?? []) == ['ver', 'crear'] || $rol && count(array_intersect($rol['permisos']['servicios'] ?? [], ['ver', 'crear'])) === 2, $rol);
$codigo = $rol['codigo'] ?? '';
[$s, $r] = $admin->req('POST', 'usuarios/roles.php', ['nombre' => $nombreRol, 'permisos' => []]);
check('Rechaza rol con nombre repetido (422)', $s === 422, [$s, $r]);
[$s, $r] = $admin->req('POST', 'usuarios/roles.php', ['nombre' => "Malo $uid", 'permisos' => ['servicios' => ['borrar_todo']]]);
check('Rechaza acción no válida (422)', $s === 422, [$s, $r]);
[$s, $r] = $admin->req('POST', 'usuarios/roles.php', ['nombre' => "Malo2 $uid", 'permisos' => ['inexistente' => ['ver']]]);
check('Rechaza módulo no válido (422)', $s === 422, [$s, $r]);
[$s, $r] = $admin->req('POST', 'usuarios/roles.php', ['nombre' => "Malo3 $uid", 'permisos' => ['portal' => ['ver']]]);
check('Rechaza portal en un rol que no es Cliente (422)', $s === 422, [$s, $r]);
$rolAdmin = array_values(array_filter($r['roles'] ?? $admin->req('GET', 'usuarios/roles.php')[1]['roles'], fn($x) => $x['codigo'] === 'administrador'))[0];
[$s, $r] = $admin->req('POST', 'usuarios/roles.php', ['id' => $rolAdmin['id'], 'nombre' => 'Administrador', 'permisos' => []]);
check('No se puede modificar el rol Administrador (422)', $s === 422, [$s, $r]);

[$s, $r] = $admin->req('POST', 'usuarios/gestionar.php', ['nombre' => 'Despachador', 'usuario' => "desp$uid", 'password' => 'Despacho2026x', 'rol' => $codigo, 'estado' => 'activo']);
check('Crear usuario con el rol personalizado', $s === 200, [$s, $r]);
$despId = (int)($r['id'] ?? 0);
$desp = new Cliente($base);
$desp->login("desp$uid", 'Despacho2026x');
$desp->req('POST', 'usuarios/mi_password.php', ['actual' => 'Despacho2026x', 'nueva' => 'Despacho2026y']);
[$s] = $desp->req('GET', 'servicios/index.php');
check('El rol personalizado da acceso a servicios', $s === 200, $s);
[$s] = $desp->req('GET', 'clientes/index.php');
check('…y también a la lista de clientes que necesita para registrar servicios', $s === 200, $s);
[$s] = $desp->req('GET', 'facturas/index.php');
check('…pero no a facturación (403)', $s === 403, $s);
[$s, $r] = $admin->req('POST', 'usuarios/roles.php', ['id' => $rolId, 'nombre' => $nombreRol, 'descripcion' => 'Ahora con facturas', 'activo' => 1,
    'permisos' => ['servicios' => ['ver', 'crear'], 'facturas' => ['ver']]]);
check('Editar la matriz del rol', $s === 200, $r);
[$s] = $desp->req('GET', 'facturas/index.php');
check('El cambio de permisos se aplica en la siguiente petición', $s === 200, $s);

[$s, $r] = $admin->req('POST', 'usuarios/roles.php', ['id' => $rolId, 'nombre' => $nombreRol, 'activo' => 0, 'permisos' => ['servicios' => ['ver']]]);
check('No se puede desactivar un rol con usuarios activos (422)', $s === 422, [$s, $r]);
[$s, $r] = $admin->req('POST', 'usuarios/rol_eliminar.php', ['id' => $rolId]);
check('No se puede eliminar un rol con usuarios asignados (422)', $s === 422, [$s, $r]);
[$s, $r] = $admin->req('POST', 'usuarios/rol_eliminar.php', ['id' => $rolAdmin['id']]);
check('No se puede eliminar un rol del sistema (422)', $s === 422, [$s, $r]);

// Rol inactivo: el usuario que ya lo tiene se puede seguir editando (antes daba 422 «Seleccione un rol válido»).
[$s] = $admin->req('POST', 'usuarios/gestionar.php', formEdicion(buscar($admin, "desp$uid"), ['estado' => 'inactivo']));
check('Desactivar al usuario del rol', $s === 200);
[$s, $r] = $admin->req('POST', 'usuarios/roles.php', ['id' => $rolId, 'nombre' => $nombreRol, 'activo' => 0, 'permisos' => ['servicios' => ['ver']]]);
check('Desactivar el rol sin usuarios activos', $s === 200, [$s, $r]);
[$s, $r] = $admin->req('POST', 'usuarios/gestionar.php', formEdicion(buscar($admin, "desp$uid"), ['nombre' => 'Despachador editado']));
check('Editar un usuario cuyo rol está inactivo, sin cambiar el rol', $s === 200, [$s, $r]);
[$s, $r] = $admin->req('POST', 'usuarios/gestionar.php', formEdicion(buscar($admin, $uOper), ['rol' => $codigo]));
check('No se puede asignar un rol inactivo a otro usuario (422)', $s === 422, [$s, $r]);

echo "== Permisos personalizados por usuario (sin tocar el rol) ==\n";
// Dos usuarios con el mismo rol Gerencia: a uno se le agregan y quitan permisos; el otro no debe verse afectado.
$g1 = buscar($admin, "gerencia$uid");
[$s, $r] = $admin->req('POST', 'usuarios/gestionar.php', ['nombre' => 'Gerencia Dos', 'usuario' => "gerdos$uid", 'password' => 'GerenciaDos2026', 'rol' => 'gerencia', 'estado' => 'activo']);
$g2Id = (int)($r['id'] ?? 0);
foreach ([["gerencia$uid", 'ClaveBuena2026'], ["gerdos$uid", 'GerenciaDos2026']] as [$usr, $pw]) {
    $c = new Cliente($base); $c->login($usr, $pw); $c->req('POST', 'usuarios/mi_password.php', ['actual' => $pw, 'nueva' => $pw . 'z']);
}
$cg1 = new Cliente($base); $cg1->login("gerencia$uid", 'ClaveBuena2026z');
$cg2 = new Cliente($base); $cg2->login("gerdos$uid", 'GerenciaDos2026z');
[$s, $r] = $admin->req('GET', 'usuarios/permisos_usuario.php?id=' . $g1['id']);
check('Ver permisos de un usuario (rol, ajustes y efectivos)', $s === 200 && isset($r['rol'], $r['efectivos']) && $r['ajustes'] === [], $r);
$efectivos = $r['efectivos'];
$rolAntes = $r['rol'];
check('Gerencia puede ver auditoría por su rol', in_array('ver', $efectivos['auditoria'] ?? [], true), $efectivos);
[$s] = $cg1->req('GET', 'auditoria/index.php');
check('…y el usuario lo comprueba (200)', $s === 200, $s);
[$s] = $cg1->req('GET', 'usuarios/index.php');
check('Gerencia no ve usuarios por su rol (403)', $s === 403, $s);

$nuevos = $efectivos;
unset($nuevos['auditoria']);                      // quitar
$nuevos['usuarios'] = ['ver'];                    // agregar
[$s, $r] = $admin->req('POST', 'usuarios/permisos_usuario.php', ['id' => $g1['id'], 'permisos' => $nuevos]);
check('Guardar permisos personalizados del usuario', $s === 200 && ($r['ajustes'] ?? 0) > 0, [$s, $r]);
[$s] = $cg1->req('GET', 'auditoria/index.php');
check('Al usuario se le quitó auditoría (403) en su siguiente petición', $s === 403, $s);
[$s] = $cg1->req('GET', 'usuarios/index.php');
check('Al usuario se le agregó ver usuarios (200)', $s === 200, $s);
[$s, $r] = $cg1->req('GET', 'login/validar.php?action=me');
check('El menú del usuario recibe los permisos ajustados', !isset($r['user']['permisos']['auditoria']) && in_array('ver', $r['user']['permisos']['usuarios'] ?? [], true), $r['user']['permisos'] ?? $r);
[$s] = $cg2->req('GET', 'auditoria/index.php');
check('Otro usuario con el mismo rol NO se ve afectado (auditoría 200)', $s === 200, $s);
[$s] = $cg2->req('GET', 'usuarios/index.php');
check('…ni recibe el permiso agregado (usuarios 403)', $s === 403, $s);
[, $r] = $admin->req('GET', 'usuarios/roles.php');
$rolG = array_values(array_filter($r['roles'], fn($x) => $x['codigo'] === 'gerencia'))[0];
check('El rol general Gerencia no cambió', $rolG['permisos'] == $rolAntes, [$rolG['permisos'], $rolAntes]);
check('El listado marca al usuario con permisos personalizados', (int)buscar($admin, "gerencia$uid")['ajustes_permisos'] > 0 && (int)buscar($admin, "gerdos$uid")['ajustes_permisos'] === 0);
[$s, $r] = $admin->req('POST', 'usuarios/permisos_usuario.php', ['id' => $g1['id'], 'permisos' => ['facturas' => ['crear']]]);
[, $r] = $admin->req('GET', 'usuarios/permisos_usuario.php?id=' . $g1['id']);
check('Marcar una acción agrega «Ver» del mismo módulo', in_array('ver', $r['efectivos']['facturas'] ?? [], true) && in_array('crear', $r['efectivos']['facturas'] ?? [], true), $r['efectivos']);

$casosPerm = [
    'Módulo inexistente' => ['id' => $g1['id'], 'permisos' => ['nada' => ['ver']]],
    'Acción que no aplica' => ['id' => $g1['id'], 'permisos' => ['dashboard' => ['anular']]],
    'Portal a un usuario interno' => ['id' => $g1['id'], 'permisos' => ['portal' => ['ver']]],
    'Usuario administrador' => ['id' => $adminId, 'permisos' => []],
    'Usuario Cliente' => ['id' => $portalId, 'permisos' => []],
    'Usuario inexistente' => ['id' => 999999999, 'permisos' => []],
];
foreach ($casosPerm as $nombre => $body) {
    [$s, $r] = $admin->req('POST', 'usuarios/permisos_usuario.php', $body);
    check("Rechaza permisos personalizados: $nombre (422)", $s === 422, [$s, $r]);
}
[$s] = $cg2->req('POST', 'usuarios/permisos_usuario.php', ['id' => $g2Id, 'permisos' => ['usuarios' => ['ver', 'crear', 'editar']]]);
check('Un usuario sin permiso no puede darse permisos (403)', $s === 403, $s);
[$s] = $cg1->req('POST', 'usuarios/permisos_usuario.php', ['id' => $g1['id'], 'permisos' => ['usuarios' => ['ver', 'editar']]]);
check('Con «ver usuarios» tampoco puede editarlos (403)', $s === 403, $s);

[$s, $r] = $admin->req('POST', 'usuarios/permisos_usuario.php', ['id' => $g1['id'], 'restablecer' => 1]);
check('Restablecer a los permisos del rol', $s === 200 && (int)buscar($admin, "gerencia$uid")['ajustes_permisos'] === 0, [$s, $r]);
[$s] = $cg1->req('GET', 'auditoria/index.php');
check('Tras restablecer vuelve a ver auditoría (200)', $s === 200, $s);
$admin->req('POST', 'usuarios/permisos_usuario.php', ['id' => $g1['id'], 'permisos' => ['dashboard' => ['ver']]]);
[$s] = $admin->req('POST', 'usuarios/gestionar.php', formEdicion(buscar($admin, "gerencia$uid"), ['rol' => 'contabilidad']));
check('Al cambiar el rol se descartan los permisos personalizados', $s === 200 && (int)buscar($admin, "gerencia$uid")['ajustes_permisos'] === 0, $s);
[$s] = $admin->req('POST', 'usuarios/permisos_usuario.php', ['id' => $g2Id, 'permisos' => ['dashboard' => ['ver']]]);
[$s, $r] = $admin->req('POST', 'usuarios/eliminar.php', ['id' => $g2Id]);
check('Eliminar un usuario con permisos personalizados', $s === 200, [$s, $r]);

echo "== Eliminar ==\n";
[$s, $r] = $admin->req('POST', 'usuarios/eliminar.php', ['id' => $despId]);
check('Eliminar usuario', $s === 200 && buscar($admin, "desp$uid") === null, [$s, $r]);
[$s] = $desp->req('GET', 'servicios/index.php');
check('La sesión del usuario eliminado queda revocada', in_array($s, [401, 403], true), $s);
[$s, $r] = $admin->req('POST', 'usuarios/rol_eliminar.php', ['id' => $rolId]);
check('Eliminar el rol personalizado ya sin usuarios', $s === 200, [$s, $r]);
[, $r] = $admin->req('GET', 'usuarios/roles.php');
check('El rol ya no aparece', !array_filter($r['roles'], fn($x) => (int)$x['id'] === $rolId));
[$s, $r] = $admin->req('POST', 'usuarios/eliminar.php', ['id' => $admin2Id]);
check('Un administrador puede eliminar a otro administrador', $s === 200, [$s, $r]);
[$s, $r] = $admin->req('POST', 'usuarios/eliminar.php', ['id' => $portalId], false);
check('Eliminar sin token CSRF es rechazado (403)', $s === 403, [$s, $r]);
foreach ([$operId, $portalId, (int)(buscar($admin, "gerencia$uid")['id'] ?? 0), (int)(buscar($admin, "contabilidad$uid")['id'] ?? 0)] as $id) {
    if ($id) $admin->req('POST', 'usuarios/eliminar.php', ['id' => $id]);
}
check('Limpieza: usuarios de prueba eliminados', buscar($admin, $uOper) === null && buscar($admin, "portal$uid") === null);

echo "\nResultado: $ok correctas, $fail fallidas\n";
exit($fail ? 1 : 0);
