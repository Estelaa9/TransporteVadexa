import { test } from 'node:test';
import assert from 'node:assert/strict';
import { filtrarOperacion, esc } from '../frontend/js/modules/gestion.js';
const rows = [
  {id:1,fecha_servicio:'2026-09-01',estado_servicio:'programado',modalidad:'propio',tipo_servicio:'Local',placa:'ABC-123',numero_factura:''},
  {id:2,fecha_servicio:'2026-09-02',estado_servicio:'finalizado',modalidad:'tercerizado',tipo_servicio:'Provincia',conductor:'José',numero_factura:'F001-1'},
  {id:3,fecha_servicio:'2026-09-02',estado_servicio:'cancelado',numero_factura:''}
];
test('pendientes de facturar excluyen cancelados y son independientes del viaje',()=>{
  assert.deepEqual(filtrarOperacion(rows,{facturacion:'pendiente'}).map(s=>s.id),[1]);
  assert.deepEqual(filtrarOperacion(rows,{facturacion:'registrado',estado:'finalizado'}).map(s=>s.id),[2]);
});
test('filtros combinados por placa, conductor, modalidad y fechas inclusivas',()=>{
  assert.deepEqual(filtrarOperacion(rows,{buscar:' abc-123 ',desde:'2026-09-01',hasta:'2026-09-01'}).map(s=>s.id),[1]);
  assert.deepEqual(filtrarOperacion(rows,{buscar:'JOSÉ',modalidad:'tercerizado',tipo:'Provincia'}).map(s=>s.id),[2]);
  assert.equal(filtrarOperacion(rows,{modalidad:'propio',tipo:'Provincia'}).length,0);
});
test('datos operativos no se interpretan como HTML',()=>{
  assert.equal(esc('<script>"&\''),'&lt;script&gt;&quot;&amp;&#39;');
});

import { validarUsuarioForm } from '../frontend/js/modules/gestion.js';
test('formulario de usuario: editar sin contraseña es válido (no se exige la clave)', () => {
  assert.equal(validarUsuarioForm({ id: '3', nombre: 'Ana', usuario: 'ana', rol: 'gerencia', password: '' }, true), null);
});
test('formulario de usuario: mismas reglas que el servidor', () => {
  const base = { nombre: 'Ana', usuario: 'ana.p', rol: 'gerencia' };
  assert.match(validarUsuarioForm({ ...base, password: '' }, false), /10 caracteres/);
  assert.match(validarUsuarioForm({ ...base, password: 'abc123' }, true), /10 caracteres/);
  assert.match(validarUsuarioForm({ ...base, password: 'soloLetrasXyz' }, false), /letras y números/);
  assert.match(validarUsuarioForm({ ...base, password: 'Xana.p12345' }, false), /nombre de usuario/);
  assert.match(validarUsuarioForm({ ...base, usuario: 'a b' , password: 'ClaveBuena2026' }, false), /3 a 50/);
  assert.match(validarUsuarioForm({ ...base, rol: 'cliente', password: 'ClaveBuena2026' }, false), /cliente registrado/);
  assert.match(validarUsuarioForm({ ...base, rol: '', password: 'ClaveBuena2026' }, false), /rol válido/);
  assert.equal(validarUsuarioForm({ ...base, password: 'ClaveBuena2026' }, false), null);
});
