<?php
// usuarios/rol_eliminar.php - Elimina un rol creado por la empresa (permiso usuarios:anular).
// Los roles del sistema no se eliminan (se pueden desactivar) y un rol con cuentas asignadas tampoco.
require_once __DIR__ . '/../config/conexion.php';
require_auth();
require_method('POST');
$data = get_request_data();

try {
    $id = (int)($data['id'] ?? 0);
    mysqli_begin_transaction($conn);
    $rol = db_one($conn, 'SELECT id, codigo, nombre, es_sistema FROM roles WHERE id = ? FOR UPDATE', 'i', [$id]);
    if (!$rol) throw new InvalidArgumentException('Rol no encontrado.');
    if ((int)$rol['es_sistema']) throw new InvalidArgumentException('Los roles del sistema no se pueden eliminar; puede desactivarlos si no tienen usuarios activos.');
    $n = (int)db_value($conn, 'SELECT COUNT(*) FROM usuarios WHERE rol = ?', 's', [$rol['codigo']]);
    if ($n > 0) throw new InvalidArgumentException("El rol tiene $n usuario(s) asignado(s); cámbielos de rol antes de eliminarlo.");
    $antes = db_all($conn, 'SELECT modulo, accion FROM rol_permisos WHERE rol_id = ?', 'i', [$id]);
    db_query($conn, 'DELETE FROM rol_permisos WHERE rol_id = ?', 'i', [$id]);
    db_query($conn, 'DELETE FROM roles WHERE id = ?', 'i', [$id]);
    auditar('eliminar', 'roles', $id, ['codigo' => $rol['codigo'], 'nombre' => $rol['nombre'], 'permisos' => $antes], null);
    mysqli_commit($conn);
    json_response(['success' => true]);
} catch (InvalidArgumentException $e) {
    mysqli_rollback($conn);
    json_response(['success' => false, 'error' => $e->getMessage()], 422);
}
