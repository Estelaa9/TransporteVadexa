<?php
// usuarios/eliminar.php - Elimina una cuenta (permiso usuarios:anular).
// No se puede eliminar la propia cuenta, ni el último administrador activo, y solo un administrador elimina a otro.
// La auditoría conserva el nombre de usuario en cada registro, así que el historial no se pierde.
require_once __DIR__ . '/../config/conexion.php';
require_auth();
require_method('POST');
$data = get_request_data();

try {
    $id = (int)($data['id'] ?? 0);
    if ($id <= 0) throw new InvalidArgumentException('Usuario no válido.');
    mysqli_begin_transaction($conn);
    $u = db_one($conn, 'SELECT id, nombre, usuario, rol, estado, cliente_id FROM usuarios WHERE id = ? FOR UPDATE', 'i', [$id]);
    if (!$u) throw new InvalidArgumentException('Usuario no encontrado.');
    if ((int)$u['id'] === (int)$_SESSION['user_id']) throw new InvalidArgumentException('No puede eliminar su propia cuenta.');
    if ($u['rol'] === 'administrador') {
        if (!rbac_es_admin()) throw new InvalidArgumentException('Solo un administrador puede eliminar a otro administrador.');
        $admins = (int)db_value($conn, "SELECT COUNT(*) FROM usuarios WHERE rol = 'administrador' AND estado = 'activo' AND id <> ?", 'i', [$id]);
        if ($admins === 0) throw new InvalidArgumentException('Debe quedar al menos un administrador activo.');
    }
    db_query($conn, 'DELETE FROM usuarios WHERE id = ?', 'i', [$id]);
    auditar('eliminar', 'usuarios', $id, $u, null);
    mysqli_commit($conn);
    json_response(['success' => true]);
} catch (InvalidArgumentException $e) {
    mysqli_rollback($conn);
    json_response(['success' => false, 'error' => $e->getMessage()], 422);
}
