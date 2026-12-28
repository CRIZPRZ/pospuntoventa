# Mapa de producto: dónde vive cada cosa

Este archivo lista **todos los lugares** donde se crea, edita, filtra o muestra un producto,
en backend (`ventas/`) y frontend (`ventas-frontend/`).

> **Regla:** al agregar un atributo nuevo de producto (como `marca_id`, `categoria_id` o
> `proveedor_id`), recorre esta lista completa y decide en cada punto si aplica. Si un punto no
> aplica, anótalo aquí con el motivo. Al terminar, actualiza este archivo.

La marca (`marca_id`, 2026-12-18) es el ejemplo de referencia: está implementada en cada punto.

> **¿Campo fijo o personalizado?** Si el dato solo le sirve a algunos negocios (talla, color, material…), no agregues columna: usa los **campos personalizados** (sección 7). Solo agrega columna si EventPOS necesita el dato para su lógica (precios, stock, facturación, reportes).

## 1. Base de datos y modelo (backend)

| Qué | Dónde |
|---|---|
| Columna en `productos` | migración nueva en `database/migrations/` (ej. `2026_12_18_000001_create_marcas_table.php`) |
| `$fillable`, `$casts`, relación | `app/Models/Producto.php` |
| Catálogo (si es entidad) | modelo `app/Models/Marca.php` / `Categoria.php` (scope por tenant + `sucursal_id` en `creating`) |
| Historial de cambios (quién y de cuánto a cuánto) | `HistorialProductoService::CAMPOS` |
| Relaciones cargadas en respuestas | `ProductoController::RELACIONES` (lo usan index, show, store, update) |

## 2. Altas y ediciones de producto (backend)

Todos los caminos que llaman `Producto::create` / `update`:

| Camino | Archivo | Notas |
|---|---|---|
| Formulario de producto (crear/editar) | `ProductoController::store` / `update` → `validated()` | Acepta `marca_id` o `marca` (nombre → firstOrCreate) |
| Importar Excel (y vista previa y revertir) | `ImportacionProductosService`: `REGLAS`, `CAMPOS` (lo que se revierte), `diferencias()` (vista previa); etiqueta en `VistaPreviaImportacion.jsx` | Columna `marca` por nombre; lo que no viene en el archivo no se toca |
| Surtir desde foto del ticket | `TicketCompraService::confirmar` + validación en `TicketCompraController::confirmar` | Nuevos: `nuevo.marca_id` o `nuevo.marca`. Existentes: `categoria_id`/`marca_id` por renglón (llave presente = cambiar, null = quitar) |
| Lectura del ticket con IA | `GeminiLectorTicket` (prompt, schema, `limpiar`) + `TicketCompraService::emparejar` (`resolverMarca`) | Devuelve `marca: {id, nombre}` |
| Importar desde Mercado Libre | `MercadoLibreService::importarProductos` → `marcaDesdeAtributos()` | Atributo `BRAND` de la publicación |
| Publicar en Mercado Libre | `MercadoLibreService::publishItem` | `BRAND` cae a `producto->marca->nombre` si no viene |
| Agregar existencias / entradas | `ProductoController::agregarStock`, `InventarioService::registrarEntrada` | Solo stock/costo; no crean productos |

## 3. Filtros y reportes (backend)

| Qué | Dónde |
|---|---|
| Listado / búsqueda de productos (también POS) | `ProductoController::index` (`q` busca en marca; filtros `categoria_id`, `marca_id`, `marca`) — `buscar` usa `index` |
| Kardex | `InventarioController::movimientos` (`categoria_id`, `marca_id`) |
| Reportes general / por día / top | `ReportesController::productoIdsCategoria()` (categoría y/o marca) |
| Reporte agrupado | `ReportesController::agrupadoPorCatalogo()` → `/api/reportes/categorias`, `/api/reportes/marcas` |
| Stock bajo | `ReportesController::stockBajo` (incluye `marca`) |

## 4. Permisos y rutas (backend)

| Qué | Dónde |
|---|---|
| Rutas CRUD del catálogo | `routes/api.php` (`can:ver marcas` GET, `can:gestionar marcas` mutaciones) |
| Permisos base | `database/seeders/RolesSeeder.php` + migración que los crea y asigna a roles existentes |
| Grupo en pantalla de Roles | `RolPermisoController::permisos()` |
| Mensaje de validación legible | `lang/es/validation.php` → `attributes` (ej. `marca_id` → "marca") |

## 5. Frontend

| Qué | Dónde |
|---|---|
| API del catálogo | `src/api/marcas.js` (igual `src/api/categorias.js`) |
| Página del catálogo | `src/pages/Marcas/Marcas.jsx` |
| Modal "Nueva marca" reutilizable | `src/components/shared/MarcaModal.jsx` |
| Select de catálogo con "+ Nueva" (proveedor/categoría/marca) | `src/components/shared/CatalogoSelect.jsx` — usarlo en toda pantalla que elija uno; si agregas otro catálogo, agrégalo a `TIPOS` ahí |
| Ruta + permiso | `src/App.jsx` (`RequirePermission perm="ver marcas" modulo="categorias"`) |
| Menú y título | `src/components/layout/Sidebar.jsx`, `src/components/layout/Topbar.jsx` |
| Formulario completo de producto | `src/pages/productos/modals/ProductoModal.jsx` (campo + botón "Nueva") y `src/pages/productos/schemas.js` (`schema`) |
| Alta rápida de producto | `src/components/shared/CreateProductoModal.jsx` |
| Envío del formulario (FormData con fotos) | `src/api/productos.js` → `toProductoPayload` (los ids opcionales en null se mandan vacíos para poder quitarlos) |
| Listado de productos: columna, filtro, Excel | `src/pages/productos/Productos.jsx` |
| Importar Excel: campos y alias de columnas | `src/pages/productos/schemas.js` → `IMPORT_FIELDS`, `IMPORT_ALIASES` |
| Publicar en ML (prellenado) | `ProductoModal.jsx` → `MlSection` (`marcaNombre`) y `src/pages/productos/modals/PublishMlModal.jsx` (`brand`) |
| Kardex: filtros | `src/pages/inventario/Inventario.jsx` → `KardexTab` |
| Surtir desde ticket: por producto nuevo | `src/pages/inventario/TicketFotoTab.jsx` (`Fila`, `aFila`, `guardar`) |
| Reportes: filtro | `src/pages/reportes/Reportes.jsx` (`filtrado`, `filtroNombre`) |
| Roles: grupo de permisos | `src/pages/roles/Roles.jsx` → `MODULOS`, `PERM_LABELS` |
| Plan / módulos de superadmin | `src/constants/modulos.js`, `superadmin/Planes.jsx`, `Empresas.jsx` — **marcas no es módulo de plan**: es submódulo de `categorias` (`Empresa::SUBMODULOS`, `GRUPOS_MODULOS`) |

## 6. Tests

| Qué | Dónde |
|---|---|
| Marca de punta a punta | `tests/Feature/MarcasTest.php` |
| Ticket con IA | `tests/Feature/TicketCompraTest.php` |
| Reportes / kardex | `tests/Feature/ReportesCategoriaTest.php`, `tests/Feature/KardexInventarioTest.php` |

## Puntos revisados que no aplican a la marca

- `src/pages/productos/FilterDrawer.jsx`: ningún componente lo usa; los filtros viven en `Productos.jsx`.
- POS (`src/pages/pos/POS.jsx`): no tiene filtro por categoría; la búsqueda usa `/productos` y ya encuentra por nombre de marca.
- `venta_items`: no guarda categoría ni marca. Los reportes usan la marca **actual** del producto.

## 7. Campos personalizados (2026-12-18)

Datos extra que define cada negocio (Talla, Color, Material…). No hay columna por campo: el catálogo es
`campos_producto` y los valores van en `productos.atributos` (JSON `{id del campo: valor}`).

| Qué | Dónde |
|---|---|
| Catálogo + tipos (`texto`, `numero`, `lista`) | `app/Models/CampoProducto.php` (`normalizar()`), migración `2026_12_18_000002_create_campos_producto_table.php` |
| CRUD | `CampoProductoController`, rutas `campos-producto` (GET `ver productos`, cambios `gestionar productos`) |
| Guardar valores (formulario e importación) | `ProductoController::normalizarAtributos()` (desde `validated()` e `ImportacionProductosService`) |
| Filtro y búsqueda | `ProductoController::index` (`campo_id` + `campo_valor`; `q` busca también en los valores) |
| Frontend: API y utilidades | `src/api/camposProducto.js` (`valorCampo`, `adivinarTipo`) |
| Frontend: administrar campos | `src/pages/productos/modals/CamposProductoModal.jsx` (botón **Campos** en Productos) |
| Frontend: formulario | `ProductoModal.jsx`, sección "Más datos" (estado `atributos`, se manda completo) |
| Frontend: listado | `Productos.jsx`: columnas de los campos con `mostrar_en_tabla`, filtro "Otro campo…", exportar Excel |
| Frontend: importar Excel | `ImportarExcelModal.jsx`: cada columna puede ir a "Mis campos" o "+ Crear campo «Título»" (tipo adivinado) |
| Tests | `tests/Feature/CamposProductoTest.php` |

No aplica: alta rápida (`CreateProductoModal`, se completan desde Productos), ticket con IA (el ticket no trae esos datos),
Mercado Libre (sus atributos dependen de la categoría de ML), kardex y reportes (pendiente si se necesita).

## 8. Varios proveedores (2026-12-19)

`productos.proveedor_id` es el principal; todos (incluido ese) van en `producto_proveedor` con su `ultimo_costo`.

| Qué | Dónde |
|---|---|
| Modelo | `Producto::proveedores()`, `guardarProveedores()`, `ligarProveedor()`; `Proveedor::productos()` |
| Formulario y filtro | `ProductoController::validated` / `extraerProveedores` / `index` |
| Importar Excel | `ImportacionProductosService` (`otros_proveedores`), `schemas.js` |
| Surtir y ticket | `InventarioService::registrarEntrada`, `TicketCompraService::confirmar` |
| Frontend | `modals/ProveedoresProducto.jsx`, `utils/proveedores.js`, `Productos.jsx` (+N), `exportarInventario.js`, `Inventario.jsx` (costo sugerido), `api/productos.js` (JSON en FormData) |
| Tests | `tests/Feature/ProveedoresMultiplesTest.php` |

No aplica: alta rápida (`CreateProductoModal`: un proveedor; los demás se agregan desde Productos), cortes (solo el principal,
para no duplicar la venta), reportes y kardex (no filtran por proveedor), Mercado Libre.

## 9. Mayoreo por cantidad (2026-12-23)

`productos.precio_mayoreo` + `productos.mayoreo_desde` (vacío = `config.inventario.mayoreo_desde`).

| Qué | Dónde |
|---|---|
| Regla y valor calculado `mayoreo_minimo` | `Producto::mayoreoMinimo()`, `InventarioService::mayoreoGeneral()`, `ProductoController::index` / `agregarStock` |
| Guardar, importar, historial | `ProductoController::validated`, `ImportacionProductosService`, `HistorialProductoService::CAMPOS` |
| Frontend | `utils/mayoreo.js`, `cartStore.js`, `POS.jsx`, `VerificadorPreciosModal.jsx`, `ProductoModal.jsx`, `schemas.js`, `ImportarExcelModal.jsx`, `VistaPreviaImportacion.jsx`, `Configuracion.jsx` |
| Tests | `tests/Feature/MayoreoTest.php` |

No aplica: alta rápida y ticket con IA (no capturan mayoreo; usan el mínimo general), exportar Excel (es lista de surtido, no
trae precio de mayoreo), Mercado Libre (un solo precio), kardex y reportes (usan lo cobrado).

## 10. Kits (2026-12-23)

`productos.es_kit` + `producto_kit`. Existencias y costo se calculan de sus piezas; en la BD quedan en 0.

| Qué | Dónde |
|---|---|
| Reglas y valores calculados | `KitService`, `Producto::piezasKit()` / `enKits()` / `rechazarSiEsKit()` |
| Alta y edición | `KitController` (registra "Contenido del kit" en el historial), `modals/KitModal.jsx` |
| Venta, cancelación, devolución | `VentaController`, `DevolucionService` (`venta_items.componentes`) |
| Filtro | `ProductoController::index` (`kits=sin` / `solo`) |
| Frontend | `utils/kits.js`, `cartStore.js`, `POS.jsx`, `Productos.jsx`, `utils/stock.js` |
| Tests | `tests/Feature/KitsTest.php` |

No aplica: importar y exportar Excel, surtir, ticket con IA y ajuste (se hacen con las piezas), alta rápida (`CreateProductoModal`),
Mercado Libre, `HistorialProductoService::CAMPOS` (`es_kit` no cambia; el contenido lo registra `KitController`).

## 11. Venta a granel: kilo, litro y metro (2026-12-26)

`productos.unidad` (`pieza` | `kg` | `litro` | `metro`). Las tres últimas aceptan fracciones en existencias y ventas.

| Qué | Dónde |
|---|---|
| Reglas, texto y claves SAT | `App\Support\Cantidad`, `App\Casts\CantidadCast`; en el frontend `utils/cantidad.js` |
| Validación al guardar | `Producto::saving` (fracción por pieza, granel dentro de un kit), `ProductoController::validated` |
| Venta, devolución, cancelación | `VentaController`, `DevolucionService`, `venta_items.unidad` |
| Inventario | `InventarioService`, `InventarioController`, `ComprasService`, `EvolucionInventarioService` |
| Importar, ticket con IA, historial | `ImportacionProductosService`, `TicketCompraService`, `HistorialProductoService::CAMPOS` |
| Factura | `FacturacionController::buildNormalizedInvoice` (KGM, LTR, MTR) |
| Frontend | `PesoModal.jsx`, `POS.jsx`, `cartStore.js`, `ProductoModal.jsx`, `CreateProductoModal.jsx`, `schemas.js`, `exportarInventario.js`, `TicketFotoTab.jsx`, `Inventario.jsx`, `AjusteInventarioModal.jsx`, `DevolucionModal.jsx`, `ticketLayout.js`, `Configuracion.jsx` |
| Tests | `tests/Feature/VentaGranelTest.php` |

No aplica: kits, venta libre y productos negados (solo enteros), promociones 3x2 y "2 por $150", mayoreo general del negocio,
filtro de Productos. Mercado Libre publica solo la parte entera.

## 12. Catálogo del POS (2026-12-26)

Un campo que el POS necesite para vender (precio, regla, unidad…) se agrega también al `select` de `ProductoController::catalogoPos`:
el producto escaneado sale de ahí y no de `GET /productos`. No incluir costos. Test: `tests/Feature/CatalogoPosTest.php`.
