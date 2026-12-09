<?php
// clientes/index.php - Listado y consulta de clientes.
require_once __DIR__ . '/../config/conexion.php';
require_once __DIR__ . '/../config/crud.php';
require_auth();
require_method('GET');

if (($_GET['action'] ?? '') === 'get' || isset($_GET['id'])) {
    crud_obtener($conn, 'SELECT * FROM clientes WHERE id = ?', (int)($_GET['id'] ?? 0), 'Cliente');
}
[$limit, $offset] = crud_paginacion();
$where = [];
$types = '';
$params = [];
$tipo = (string)($_GET['tipo'] ?? '');
if ($tipo !== '') { $where[] = 'tipo_cliente = ?'; $types .= 's'; $params[] = $tipo; }
// categoria: 'frecuente' (directorio), 'paso' (clientes de una sola vez) o vacío (todos).
$categoria = (string)($_GET['categoria'] ?? '');
if (in_array($categoria, ['frecuente', 'paso'], true)) { $where[] = 'categoria = ?'; $types .= 's'; $params[] = $categoria; }
$sqlWhere = $where ? ' WHERE ' . implode(' AND ', $where) : '';
$rows = db_all($conn, "SELECT * FROM clientes$sqlWhere ORDER BY id DESC LIMIT ? OFFSET ?", $types . 'ii', array_merge($params, [$limit, $offset]));
json_response(['success' => true, 'total' => (int)db_value($conn, "SELECT COUNT(*) FROM clientes$sqlWhere", $types, $params), 'data' => $rows]);
