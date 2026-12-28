<?php

use App\Http\Controllers\Api\SuperAdmin\EmpresaController as SuperAdminEmpresaController;
use App\Http\Controllers\Api\SuperAdmin\PlanController as SuperAdminPlanController;
use App\Http\Controllers\Api\SuperAdmin\RevisionCuentasController;
use App\Http\Controllers\Api\SuperAdmin\ConfigFiscalController as SuperAdminConfigFiscalController;
use App\Http\Controllers\Api\SuscripcionFacturaController;
use App\Http\Controllers\Api\BillingController;
use App\Http\Controllers\Api\PasswordResetController;
use App\Http\Controllers\Api\WebhookController;
use App\Http\Controllers\Api\AbonoController;
use App\Http\Controllers\Api\CotizacionController;
use App\Http\Controllers\Api\PedidoController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CajaController;
use App\Http\Controllers\Api\FondoCajaController;
use App\Http\Controllers\Api\CategoriaController;
use App\Http\Controllers\Api\KitController;
use App\Http\Controllers\Api\MarcaController;
use App\Http\Controllers\Api\PromocionController;
use App\Http\Controllers\Api\RepartoDineroController;
use App\Http\Controllers\Api\MetaVentaController;
use App\Http\Controllers\Api\PrimerosPasosController;
use App\Http\Controllers\Api\ClienteController;
use App\Http\Controllers\Api\ConfiguracionController;
use App\Http\Controllers\Api\CortesController;
use App\Http\Controllers\Api\MercadoLibreController;
use App\Http\Controllers\Api\ProductoController;
use App\Http\Controllers\Api\ComprasController;
use App\Http\Controllers\Api\InventarioController;
use App\Http\Controllers\Api\RegisterController;
use App\Http\Controllers\Api\UsuarioController;
use App\Http\Controllers\Api\VentaController;
use App\Http\Controllers\Api\ReportesController;
use App\Http\Controllers\Api\ProveedorController;
use App\Http\Controllers\Api\PagoProveedorController;
use App\Http\Controllers\Api\RolPermisoController;
use App\Http\Controllers\Api\FacturacionController;
use App\Http\Controllers\Api\WhatsAppController;
use App\Http\Controllers\Api\SucursalController;
use App\Http\Controllers\Api\CamaraController;
use App\Http\Controllers\Api\UbicacionController;
use App\Http\Controllers\Api\AgentController;
use App\Http\Controllers\Api\DesktopLicenseController;
use App\Http\Controllers\Api\SuperAdmin\DesktopReleaseController;
use Illuminate\Support\Facades\Route;

Route::post('register', [RegisterController::class, 'register'])->middleware('throttle:register');

Route::prefix('auth')->group(function () {
    Route::post('login', [AuthController::class, 'login']);
    Route::post('forgot-password', [PasswordResetController::class, 'forgotPassword']);
    Route::post('reset-password',  [PasswordResetController::class, 'resetPassword']);
    Route::middleware('auth:sanctum')->group(function () {
        Route::post('logout', [AuthController::class, 'logout']);
        Route::get('me', [AuthController::class, 'me']);
        // Mi perfil: nombre, correo y contraseña del propio usuario
        Route::put('perfil', [AuthController::class, 'actualizarPerfil'])->middleware('throttle:10,1');
    });
});

// Billing sin check.trial — el tenant siempre debe poder ver su plan y pagar
Route::middleware('auth:sanctum')->group(function () {
    Route::get('planes/mi-plan', [BillingController::class, 'miPlan']);
    Route::get('billing/invoices', [BillingController::class, 'invoices']);
    Route::post('billing/invoices/{stripeInvoiceId}/solicitar-factura', [SuscripcionFacturaController::class, 'solicitar']);
    Route::post('billing/invoices/{stripeInvoiceId}/auto-facturar', [SuscripcionFacturaController::class, 'autoFacturar']);
    Route::get('billing/invoices/{stripeInvoiceId}/factura', [SuscripcionFacturaController::class, 'show']);
    Route::get('billing/invoices/{stripeInvoiceId}/factura/xml', [SuscripcionFacturaController::class, 'downloadXml']);
    Route::get('billing/invoices/{stripeInvoiceId}/factura/pdf', [SuscripcionFacturaController::class, 'downloadPdf']);
    Route::post('checkout/crear-sesion', [BillingController::class, 'crearSesion']);
    Route::post('billing/cambiar-plan', [BillingController::class, 'cambiarPlan']);
    Route::post('billing/portal', [BillingController::class, 'crearPortal']);
    Route::post('billing/comprar-timbres', [BillingController::class, 'comprarTimbres']);
    Route::get('desktop/license', [DesktopLicenseController::class, 'me']);
    Route::post('desktop/license/activate', [DesktopLicenseController::class, 'activate']);
    Route::post('desktop/license/deactivate-device', [DesktopLicenseController::class, 'deactivateDevice']);
});

Route::post('desktop/license/validate', [DesktopLicenseController::class, 'validateLicense']);
Route::post('desktop/license/activate-device', [DesktopLicenseController::class, 'activateByEmail'])
    ->middleware('throttle:desktop-activate');

Route::middleware(['auth:sanctum', 'check.trial'])->group(function () {

    // Dashboard
    Route::middleware('can:ver dashboard')->group(function () {
    });

    // Productos
    Route::middleware('can:ver productos')->group(function () {
        Route::get('productos/buscar', [ProductoController::class, 'buscar']);
        Route::get('productos', [ProductoController::class, 'index']);
        Route::get('productos/catalogo-pos', [ProductoController::class, 'catalogoPos']);
        Route::get('productos/mas-vendidos', [ProductoController::class, 'masVendidos']);
        Route::get('productos/{producto}', [ProductoController::class, 'show']);
        // Campos personalizados de producto (Talla, Color…)
        Route::get('campos-producto', [\App\Http\Controllers\Api\CampoProductoController::class, 'index']);
    });
    // Surtir stock: 'registrar entradas' O 'gestionar productos' (se valida en el controlador).
    Route::post('productos/{producto}/agregar-stock', [ProductoController::class, 'agregarStock']);
    // Submódulo Inventario. El historial de un producto y los negados quedan fuera: se usan desde Productos y el POS.
    Route::middleware('module:inventario')->group(function () {
        Route::post('inventario/entradas', [InventarioController::class, 'registrarEntrada']);
        // Ajuste rápido de existencia desde el kardex ('gestionar productos', validado en el controlador)
        Route::post('inventario/ajuste', [InventarioController::class, 'ajustar']);
        // Surtir desde la foto del ticket del proveedor (lectura con IA + revisión).
        Route::post('inventario/ticket/leer', [\App\Http\Controllers\Api\TicketCompraController::class, 'leer'])->middleware('throttle:ticket-ia');
        Route::post('inventario/ticket/confirmar', [\App\Http\Controllers\Api\TicketCompraController::class, 'confirmar']);

        // Qué comprar, pedidos a proveedores y mercancía estancada (permisos en el controlador)
        Route::get('inventario/compras', [ComprasController::class, 'sugerencia']);
        Route::get('inventario/estancada', [ComprasController::class, 'estancada']);
        Route::get('inventario/pedidos-proveedor', [ComprasController::class, 'pedidos']);
        Route::post('inventario/pedidos-proveedor', [ComprasController::class, 'guardarPedido']);
        Route::post('inventario/pedidos-proveedor/{pedido}/recibir', [ComprasController::class, 'recibir'])->whereNumber('pedido');
        Route::post('inventario/pedidos-proveedor/{pedido}/cancelar', [ComprasController::class, 'cancelar'])->whereNumber('pedido');
    });

    // Productos negados: se anotan desde el POS
    Route::get('inventario/negados', [ComprasController::class, 'negados']);
    Route::post('inventario/negados', [ComprasController::class, 'anotarNegado']);
    Route::post('inventario/negados/lista', [ComprasController::class, 'negadosEnLista']);
    Route::post('inventario/negados/surtir', [ComprasController::class, 'surtirNegados']);
    Route::post('inventario/negados/{negado}/quitar', [ComprasController::class, 'quitarNegado'])->whereNumber('negado');

    // Kardex
    Route::middleware('can:ver inventario')->group(function () {
        Route::get('inventario/movimientos', [InventarioController::class, 'movimientos'])->middleware('module:inventario');
        Route::get('inventario/productos/{producto}/kardex', [InventarioController::class, 'kardexProducto'])->withTrashed();
        Route::get('inventario/productos/{producto}/cambios', [InventarioController::class, 'cambiosProducto'])->whereNumber('producto');
        Route::get('inventario/entradas', [InventarioController::class, 'entradas'])->middleware('module:inventario');
        Route::get('inventario/entradas/{entrada}', [InventarioController::class, 'entrada'])->middleware('module:inventario');
    });

    Route::middleware('can:gestionar productos')->group(function () {
        Route::post('campos-producto', [\App\Http\Controllers\Api\CampoProductoController::class, 'store']);
        Route::put('campos-producto/{campo}', [\App\Http\Controllers\Api\CampoProductoController::class, 'update']);
        Route::delete('campos-producto/{campo}', [\App\Http\Controllers\Api\CampoProductoController::class, 'destroy']);
        Route::post('productos', [ProductoController::class, 'store']);
        Route::post('kits', [KitController::class, 'store']);
        Route::put('kits/{kit}', [KitController::class, 'update']);
        Route::post('productos/importar', [ProductoController::class, 'importar']);
        Route::post('productos/importar/previa', [ProductoController::class, 'importarPrevia']);
        Route::get('importaciones-productos', [ProductoController::class, 'importaciones']);
        Route::get('importaciones-productos/{importacion}', [ProductoController::class, 'importacionPlan']);
        Route::post('importaciones-productos/{importacion}/revertir', [ProductoController::class, 'revertirImportacion']);
        Route::put('productos/{producto}', [ProductoController::class, 'update']);
        Route::delete('productos/{producto}', [ProductoController::class, 'destroy']);
        Route::post('productos/{producto}/imprimir-etiqueta', [ProductoController::class, 'imprimirEtiqueta']);
    });

    // Categorías
    Route::middleware('can:ver categorias')->group(function () {
        Route::get('categorias', [CategoriaController::class, 'index']);
        Route::get('categorias/{categoria}', [CategoriaController::class, 'show']);
    });
    Route::middleware('can:gestionar categorias')->group(function () {
        Route::post('categorias', [CategoriaController::class, 'store']);
        Route::put('categorias/{categoria}', [CategoriaController::class, 'update']);
        Route::delete('categorias/{categoria}', [CategoriaController::class, 'destroy']);
    });

    // Meta de venta del día/semana: la ve cualquier usuario del negocio (también el cajero en el POS)
    Route::get('metas/avance', [MetaVentaController::class, 'avance']);
    Route::get('primeros-pasos', PrimerosPasosController::class);

    // Reparto de lo vendido entre deudas, gastos fijos y ahorro (solo registro, no mueve caja)
    Route::middleware(['can:ver reparto', 'module:reparto'])->group(function () {
        Route::get('reparto/apartados', [RepartoDineroController::class, 'apartados']);
        Route::get('reparto/sugerencia', [RepartoDineroController::class, 'sugerencia']);
        Route::get('reparto/repartos', [RepartoDineroController::class, 'index']);
    });
    Route::middleware(['can:gestionar reparto', 'module:reparto'])->group(function () {
        Route::post('reparto/apartados', [RepartoDineroController::class, 'guardarApartado']);
        Route::put('reparto/apartados/{apartado}', [RepartoDineroController::class, 'guardarApartado']);
        Route::delete('reparto/apartados/{apartado}', [RepartoDineroController::class, 'borrarApartado']);
        Route::post('reparto/repartos', [RepartoDineroController::class, 'store']);
        Route::delete('reparto/repartos/{reparto}', [RepartoDineroController::class, 'destroy']);
    });

    // Promociones: el POS las lee sin permiso (las necesita el cajero)
    Route::get('promociones/pos', [PromocionController::class, 'pos']);
    Route::middleware(['can:gestionar promociones', 'module:promociones'])->group(function () {
        Route::get('promociones', [PromocionController::class, 'index']);
        Route::post('promociones', [PromocionController::class, 'store']);
        Route::put('promociones/{promocion}', [PromocionController::class, 'update']);
        Route::patch('promociones/{promocion}/toggle', [PromocionController::class, 'toggle']);
        Route::delete('promociones/{promocion}', [PromocionController::class, 'destroy']);
    });

    // Marcas (mismo funcionamiento que categorías)
    Route::middleware('can:ver marcas')->group(function () {
        Route::get('marcas', [MarcaController::class, 'index']);
        Route::get('marcas/{marca}', [MarcaController::class, 'show']);
    });
    Route::middleware(['can:gestionar marcas', 'module:marcas'])->group(function () {
        Route::post('marcas', [MarcaController::class, 'store']);
        Route::put('marcas/{marca}', [MarcaController::class, 'update']);
        Route::delete('marcas/{marca}', [MarcaController::class, 'destroy']);
    });

    // Clientes
    Route::middleware('can:ver clientes')->group(function () {
        Route::get('clientes', [ClienteController::class, 'index']);
        Route::get('clientes/{cliente}', [ClienteController::class, 'show']);
        Route::get('clientes/{cliente}/resumen', [AbonoController::class, 'resumen']);
        Route::get('clientes/{cliente}/puntos', [ClienteController::class, 'puntos']);
    });
    Route::middleware('can:gestionar clientes')->group(function () {
        Route::post('clientes', [ClienteController::class, 'store']);
        Route::put('clientes/{cliente}', [ClienteController::class, 'update']);
        Route::delete('clientes/{cliente}', [ClienteController::class, 'destroy']);
        Route::post('clientes/{cliente}/recordar-pago-whatsapp', [ClienteController::class, 'recordarPagoWhatsApp'])
            ->middleware(['module:whatsapp', 'throttle:whatsapp']);
    });

    // Abonos
    Route::middleware('can:ver abonos')->group(function () {
        Route::get('abonos', [AbonoController::class, 'index']);
    });
    Route::middleware('can:gestionar abonos')->group(function () {
        Route::get('abonos/cajas', [AbonoController::class, 'cajas']);
        Route::post('abonos', [AbonoController::class, 'store']);
    });

    // Ventas
    Route::middleware('can:ver ventas')->group(function () {
        Route::get('ventas', [VentaController::class, 'index']);
        Route::get('ventas/{venta}', [VentaController::class, 'show']);
        Route::get('ventas/{venta}/ticket', [VentaController::class, 'ticket']);
        Route::post('ventas/{venta}/imprimir-termico', [VentaController::class, 'imprimirTermico']);
        Route::post('ventas/{venta}/enviar-whatsapp', [VentaController::class, 'enviarWhatsApp'])
            ->middleware(['module:whatsapp', 'throttle:whatsapp']);
     });
    Route::middleware('can:realizar ventas')->group(function () {
        Route::post('ventas', [VentaController::class, 'store']);
    });
    Route::middleware('can:cancelar ventas')->group(function () {
        Route::post('ventas/{venta}/cancelar', [VentaController::class, 'cancelar']);
        Route::post('ventas/{venta}/devolucion', [VentaController::class, 'devolver']);
        Route::post('ventas/{venta}/devolucion/previa', [VentaController::class, 'devolucionPrevia']);
    });

    // Caja
    Route::prefix('caja')->group(function () {
        Route::get('actual', [CajaController::class, 'actual']);
        // Fondo mínimo para abrir (también en /configuracion).
        Route::get('apertura', [CajaController::class, 'apertura']);
        Route::post('abrir', [CajaController::class, 'abrir']);
        Route::post('cerrar', [CajaController::class, 'cerrar']);
        // Entrega de turno: cierra con el conteo y abre la caja de quien recibe con ese fondo.
        Route::get('receptores', [CajaController::class, 'receptores']);
        Route::post('entregar', [CajaController::class, 'entregar']);
        Route::get('cortes', [CajaController::class, 'cortes']);
        Route::get('cortes/{caja}', [CajaController::class, 'corte']);
        // Cajas que crea el negocio, además de la principal (crear/editar/eliminar/cancelar: solo admin, en el controlador)
        Route::middleware('can:gestionar caja')->group(function () {
            Route::get('fondos', [FondoCajaController::class, 'index']);
            Route::post('fondos', [FondoCajaController::class, 'store']);
            Route::put('fondos/principal', [FondoCajaController::class, 'renombrarPrincipal']);
            Route::put('fondos/{fondo}', [FondoCajaController::class, 'update'])->whereNumber('fondo');
            Route::post('fondos/{fondo}/conteo', [FondoCajaController::class, 'contar'])->whereNumber('fondo');
            Route::delete('fondos/{fondo}', [FondoCajaController::class, 'destroy'])->whereNumber('fondo');
            Route::get('movimientos', [FondoCajaController::class, 'movimientos']);
            Route::post('movimientos', [FondoCajaController::class, 'registrar']);
            Route::post('movimientos/{movimiento}/cancelar', [FondoCajaController::class, 'cancelar'])->whereNumber('movimiento');
        });
    });

    // Cortes
    Route::middleware('can:ver cortes')->group(function () {
        Route::get('cortes/hoy', [CortesController::class, 'hoy']);
        Route::get('cortes/periodo', [CortesController::class, 'periodo']);
        Route::post('cortes/compartir', [CortesController::class, 'compartir'])->middleware('throttle:20,1');
        Route::get('cortes/{id}/ticket', [CortesController::class, 'ticket']);
    });
    Route::middleware('can:gestionar cortes')->group(function () {
        Route::post('cortes/generar', [CortesController::class, 'generar']);
    });

    // Lo más vendido: Reportes y Dashboard (permiso 'ver reportes' o 'ver dashboard', validado en el controlador)
    Route::get('reportes/estrellas', [ReportesController::class, 'estrellas']);
    // Filtro por empleado de Ventas y Reportes ('ver ventas' o 'ver reportes', validado en el controlador)
    Route::get('reportes/empleados', [ReportesController::class, 'empleados']);


    // Reportes
    Route::middleware('can:ver reportes')->group(function () {
        Route::prefix('reportes')->group(function () {
            Route::get('evolucion-inventario', [ReportesController::class, 'evolucionInventario']);
            Route::get('general', [ReportesController::class, 'general']);
            Route::get('ventas-por-dia', [ReportesController::class, 'ventasPorDia']);
            Route::get('productos-top', [ReportesController::class, 'productosTop']);
            Route::get('categorias', [ReportesController::class, 'categoriasReporte']);
            Route::get('marcas', [ReportesController::class, 'marcasReporte']);
            Route::get('clientes', [ReportesController::class, 'clientesReporte']);
            Route::get('proveedores', [ReportesController::class, 'proveedoresReporte']);
            Route::get('horas', [ReportesController::class, 'horasReporte']);
            Route::get('por-empleado', [ReportesController::class, 'porEmpleado']);
            Route::get('stock-bajo', [ReportesController::class, 'stockBajo']);
        });
    });

    // Proveedores
    Route::middleware('can:ver proveedores')->group(function () {
        Route::get('proveedores', [ProveedorController::class, 'index']);
        Route::get('proveedores/{proveedor}', [ProveedorController::class, 'show']);
    });
    Route::middleware('can:gestionar proveedores')->group(function () {
        Route::post('proveedores', [ProveedorController::class, 'store']);
        Route::put('proveedores/{proveedor}', [ProveedorController::class, 'update']);
        Route::patch('proveedores/{proveedor}/toggle', [ProveedorController::class, 'toggle']);
        Route::delete('proveedores/{proveedor}', [ProveedorController::class, 'destroy']);
    });

    // Pagos a proveedores
    Route::middleware('can:ver pagos proveedores')->group(function () {
        Route::get('pagos-proveedores', [PagoProveedorController::class, 'index']);
    });
    Route::middleware('can:gestionar pagos proveedores')->group(function () {
        Route::post('pagos-proveedores', [PagoProveedorController::class, 'store']);
        Route::put('pagos-proveedores/{pagoProveedor}', [PagoProveedorController::class, 'update']);
        Route::delete('pagos-proveedores/{pagoProveedor}', [PagoProveedorController::class, 'destroy']);
    });

    // Usuarios
    Route::middleware('can:ver usuarios')->group(function () {
        Route::get('usuarios', [UsuarioController::class, 'index']);
        Route::get('usuarios/{usuario}', [UsuarioController::class, 'show']);
    });
    Route::middleware('can:gestionar usuarios')->group(function () {
        Route::post('usuarios', [UsuarioController::class, 'store']);
        Route::put('usuarios/{usuario}', [UsuarioController::class, 'update']);
        Route::patch('usuarios/{usuario}/toggle', [UsuarioController::class, 'toggle']);
        Route::delete('usuarios/{usuario}', [UsuarioController::class, 'destroy']);
    });

    // Configuración. Leerla es para todos (logo, tickets, puntos…); sin permiso llega recortada (`show`).
    Route::get('configuracion', [ConfiguracionController::class, 'show']);
    Route::get('configuracion/logo', [ConfiguracionController::class, 'logo']); // para imprimirlo por USB
    Route::middleware('can:gestionar configuracion')->group(function () {
        Route::put('configuracion', [ConfiguracionController::class, 'update']);
        Route::patch('configuracion', [ConfiguracionController::class, 'update']);
        Route::post('configuracion/logo', [ConfiguracionController::class, 'uploadLogo']);
        Route::post('configuracion/prueba-impresion', [ConfiguracionController::class, 'pruebaImpresion']);
        Route::delete('configuracion/logo', [ConfiguracionController::class, 'deleteLogo']);
        Route::post('configuracion/test-correo', [ConfiguracionController::class, 'testCorreo']);
    });
    Route::middleware(['can:gestionar configuracion', 'module:whatsapp', 'throttle:whatsapp'])->group(function () {
        Route::post('whatsapp/connect', [WhatsAppController::class, 'connect']);
        Route::post('whatsapp/complete', [WhatsAppController::class, 'complete']);
        Route::get('whatsapp/qr', [WhatsAppController::class, 'qr']);
        Route::get('whatsapp/status', [WhatsAppController::class, 'status']);
        Route::post('whatsapp/test', [WhatsAppController::class, 'test']);
        Route::post('whatsapp/disconnect', [WhatsAppController::class, 'disconnect']);
    });

    // Cotizaciones
    Route::middleware('can:ver cotizaciones')->group(function () {
        Route::get('cotizaciones', [CotizacionController::class, 'index']);
        Route::get('cotizaciones/{cotizacion}', [CotizacionController::class, 'show']);
        Route::get('cotizaciones/{cotizacion}/ticket', [CotizacionController::class, 'ticket']);
    });
    Route::middleware('can:gestionar cotizaciones')->group(function () {
        Route::post('cotizaciones', [CotizacionController::class, 'store']);
        Route::put('cotizaciones/{cotizacion}', [CotizacionController::class, 'update']);
        Route::delete('cotizaciones/{cotizacion}', [CotizacionController::class, 'destroy']);
        Route::post('cotizaciones/{cotizacion}/convertir', [CotizacionController::class, 'convertir']);
        Route::post('cotizaciones/{cotizacion}/convertir-pedido', [CotizacionController::class, 'convertirAPedido']);
        Route::post('cotizaciones/{cotizacion}/enviar', [CotizacionController::class, 'enviar']);
        Route::post('cotizaciones/{cotizacion}/enviar-whatsapp', [CotizacionController::class, 'enviarWhatsApp'])
            ->middleware(['module:whatsapp', 'throttle:whatsapp']);
    });

    // Pedidos
    Route::get('pedidos/cajas', [PedidoController::class, 'cajas'])->middleware('can:gestionar pedidos'); // antes de pedidos/{pedido}
    Route::middleware('can:ver pedidos')->group(function () {
        Route::get('pedidos', [PedidoController::class, 'index']);
        Route::get('pedidos/{pedido}', [PedidoController::class, 'show']);
    });
    Route::middleware('can:gestionar pedidos')->group(function () {
        Route::post('pedidos', [PedidoController::class, 'store']);
        Route::put('pedidos/{pedido}', [PedidoController::class, 'update']);
        Route::patch('pedidos/{pedido}/status', [PedidoController::class, 'cambiarStatus']);
        Route::delete('pedidos/{pedido}', [PedidoController::class, 'destroy']);
        Route::post('pedidos/{pedido}/pagos', [PedidoController::class, 'pagar']);
        Route::post('pedidos/{pedido}/entregar', [PedidoController::class, 'entregar']);
        Route::post('pedidos/{pedido}/enviar', [PedidoController::class, 'enviar']);
        Route::post('pedidos/{pedido}/recordar', [PedidoController::class, 'recordar']);
        Route::post('pedidos/{pedido}/enviar-whatsapp', [PedidoController::class, 'enviarWhatsApp'])
            ->middleware(['module:whatsapp', 'throttle:whatsapp']);
        Route::post('pedidos/{pedido}/recordar-whatsapp', [PedidoController::class, 'recordarWhatsApp'])
            ->middleware(['module:whatsapp', 'throttle:whatsapp']);
    });

    // Sucursales
    Route::middleware('can:ver sucursales')->group(function () {
        Route::get('sucursales', [SucursalController::class, 'index']);
        Route::get('sucursales/{sucursal}', [SucursalController::class, 'show']);
        Route::get('sucursales/{sucursal}/usuarios', [SucursalController::class, 'usuarios']);
    });
    Route::middleware('can:gestionar sucursales')->group(function () {
        Route::post('sucursales', [SucursalController::class, 'store']);
        Route::put('sucursales/{sucursal}', [SucursalController::class, 'update']);
        Route::delete('sucursales/{sucursal}', [SucursalController::class, 'destroy']);
        Route::post('sucursales/{sucursal}/usuarios', [SucursalController::class, 'addUsuario']);
        Route::delete('sucursales/{sucursal}/usuarios/{usuario}', [SucursalController::class, 'removeUsuario']);
        Route::post('sucursales/{sucursal}/importar-catalogo', [SucursalController::class, 'importarCatalogo']);
    });

    // Cámaras
    Route::middleware('can:ver camaras')->group(function () {
        Route::get('camaras', [CamaraController::class, 'index']);
        Route::get('camaras/{camara}/stream', [CamaraController::class, 'streamUrl']);
    });
    Route::middleware('can:gestionar camaras')->group(function () {
        Route::post('camaras/test-connection', [CamaraController::class, 'testConnection']);
        Route::post('camaras/snapshot-venta', [CamaraController::class, 'snapshotVenta']);
        Route::post('camaras', [CamaraController::class, 'store']);
        Route::put('camaras/{camara}', [CamaraController::class, 'update']);
        Route::delete('camaras/{camara}', [CamaraController::class, 'destroy']);
        Route::post('camaras/{camara}/test', [CamaraController::class, 'testSaved']);
        Route::post('camaras/{camara}/snapshot', [CamaraController::class, 'snapshot']);
    });

    // Ubicaciones
    Route::middleware('can:ver ubicaciones')->group(function () {
        Route::get('ubicaciones', [UbicacionController::class, 'index']);
        Route::get('ubicaciones/{ubicacion}', [UbicacionController::class, 'show']);
    });
    Route::middleware('can:gestionar ubicaciones')->group(function () {
        Route::post('ubicaciones', [UbicacionController::class, 'store']);
        Route::post('ubicaciones/importar', [UbicacionController::class, 'importar']);
        Route::put('ubicaciones/{ubicacion}', [UbicacionController::class, 'update']);
        Route::patch('ubicaciones/{ubicacion}/cantidad', [UbicacionController::class, 'ajustarCantidad']);
        Route::patch('ubicaciones/{ubicacion}/toggle', [UbicacionController::class, 'toggle']);
        Route::delete('ubicaciones/{ubicacion}', [UbicacionController::class, 'destroy']);
    });

    // Roles y permisos
    Route::middleware('can:gestionar roles')->group(function () {
        Route::apiResource('roles', RolPermisoController::class)->except(['show']);
        Route::get('permisos', [RolPermisoController::class, 'permisos']);
    });

    // Facturación CFDI
    Route::middleware('can:gestionar facturacion')->prefix('facturacion')->group(function () {
        Route::post('setup',      [FacturacionController::class, 'setup']);
        Route::post('upload-csd', [FacturacionController::class, 'uploadCsd']);
        Route::post('test',       [FacturacionController::class, 'test']);
        Route::post('keys',       [FacturacionController::class, 'saveKeys']);
        Route::post('reset',           [FacturacionController::class, 'reset']);
        Route::post('actualizar-legal', [FacturacionController::class, 'actualizarLegal']);
        Route::post('confirmar-csd',    [FacturacionController::class, 'confirmarCsd']);
        Route::get('fiscor',    [FacturacionController::class, 'fiscorEstado']);
        Route::post('fiscor',   [FacturacionController::class, 'fiscorConectar'])->middleware('throttle:10,1');
        Route::delete('fiscor', [FacturacionController::class, 'fiscorDesconectar']);
    });
    Route::middleware('can:gestionar facturacion')->group(function () {
        Route::post('ventas/{venta}/facturar',        [FacturacionController::class, 'facturar']);
        Route::post('ventas/{venta}/cfdi/cancelar',   [FacturacionController::class, 'cancelarCfdi']);
        Route::post('ventas/{venta}/cfdi/reenviar',   [FacturacionController::class, 'reenviarEmail']);
        Route::post('ventas/{venta}/cfdi/whatsapp',   [FacturacionController::class, 'enviarCfdiWhatsApp'])
            ->middleware(['module:whatsapp', 'throttle:whatsapp']);
    });
    Route::middleware('can:ver facturacion')->group(function () {
        Route::get('ventas/{venta}/cfdi/xml',       [FacturacionController::class, 'downloadXml']);
        Route::get('ventas/{venta}/cfdi/pdf',       [FacturacionController::class, 'downloadPdf']);
    });

    // Mercado Libre
    Route::prefix('mercado-libre')->group(function () {

        Route::middleware('can:gestionar mercado libre')->group(function () {
            Route::get('config', [MercadoLibreController::class, 'config']);
            Route::post('config', [MercadoLibreController::class, 'saveConfig']);
            Route::get('auth-url', [MercadoLibreController::class, 'authUrl']);
            Route::post('disconnect', [MercadoLibreController::class, 'disconnect']);
            Route::post('refresh', [MercadoLibreController::class, 'refresh']);
            Route::post('sync-all-stock', [MercadoLibreController::class, 'syncAllStock']);
            Route::get('categories', [MercadoLibreController::class, 'searchCategories']);
            Route::get('site-categories', [MercadoLibreController::class, 'getSiteCategories']);
            Route::get('categories/{categoryId}/children', [MercadoLibreController::class, 'getCategoryChildren']);
            Route::get('categories/{categoryId}/attributes', [MercadoLibreController::class, 'getCategoryAttributes']);
            Route::get('categories/{categoryId}', [MercadoLibreController::class, 'getCategoryInfo']);
            Route::get('products', [MercadoLibreController::class, 'productsMeli']);
            Route::post('create-test-user', [MercadoLibreController::class, 'createTestUser']);
            Route::post('toggle-sandbox', [MercadoLibreController::class, 'toggleSandbox']);
            Route::post('clear-test-user', [MercadoLibreController::class, 'clearTestUser']);
        });

        Route::middleware('can:gestionar mercado libre')->group(function () {
            Route::post('productos/{producto}/publish', [MercadoLibreController::class, 'publish']);
            Route::post('productos/{producto}/sync-stock', [MercadoLibreController::class, 'syncStock']);
            Route::post('productos/{producto}/sync-price', [MercadoLibreController::class, 'syncPrice']);
            Route::post('productos/{producto}/pause', [MercadoLibreController::class, 'pause']);
            Route::post('productos/{producto}/reactivate', [MercadoLibreController::class, 'reactivate']);
            Route::delete('productos/{producto}/unlink', [MercadoLibreController::class, 'unlink']);
            Route::post('importar', [MercadoLibreController::class, 'importarProductos']);
            Route::post('kits/{productoMeli}', [MercadoLibreController::class, 'setKitComponentes']);
            Route::delete('kits/{productoMeli}', [MercadoLibreController::class, 'deleteKitComponentes']);
        });

        Route::middleware('can:ver mercado libre')->group(function () {
            Route::get('productos/{producto}/info', [MercadoLibreController::class, 'productInfo']);
            Route::get('mis-publicaciones', [MercadoLibreController::class, 'misPublicaciones']);
            Route::get('kits/{productoMeli}', [MercadoLibreController::class, 'getKitComponentes']);
        });
    });
});

// Borrador del instalable: enlace firmado que entrega el panel de superadmin (vence en 2 h).
Route::get('desktop-releases/version', [DesktopReleaseController::class, 'version'])->middleware('throttle:60,1');
Route::get('desktop-releases/novedades', [DesktopReleaseController::class, 'novedades'])->middleware('throttle:60,1');
Route::get('desktop-releases/{release}/borrador', [DesktopReleaseController::class, 'descargarBorrador'])
    ->middleware(['signed:relative', 'throttle:20,1'])->name('desktop-releases.borrador');

// SuperAdmin — solo accesible para is_superadmin = true
Route::middleware(['auth:sanctum', 'superadmin'])->prefix('superadmin')->group(function () {
    Route::get('empresas', [SuperAdminEmpresaController::class, 'index']);
    Route::post('empresas', [SuperAdminEmpresaController::class, 'store']);
    Route::get('empresas/{empresa}', [SuperAdminEmpresaController::class, 'show']);
    Route::put('empresas/{empresa}', [SuperAdminEmpresaController::class, 'update']);
    Route::delete('empresas/{empresa}', [SuperAdminEmpresaController::class, 'destroy']);
    Route::get('empresas/{empresa}/modulos', [SuperAdminEmpresaController::class, 'modulos']);
    Route::post('empresas/{empresa}/modulos/toggle', [SuperAdminEmpresaController::class, 'toggleModulo']);
    Route::post('empresas/{empresa}/modulos', [SuperAdminEmpresaController::class, 'setModulos']);
    Route::post('empresas/{empresa}/asignar-plan', [SuperAdminEmpresaController::class, 'asignarPlan']);
    Route::post('empresas/{empresa}/recargar-timbres', [SuperAdminEmpresaController::class, 'recargarTimbres']);
    Route::post('empresas/{empresa}/recargar-credito', [SuperAdminEmpresaController::class, 'recargarCredito']);
    Route::get('empresas/{empresa}/usuarios', [SuperAdminEmpresaController::class, 'usuarios']);
    Route::get('empresas/{empresa}/license', [SuperAdminEmpresaController::class, 'license']);
    Route::put('empresas/{empresa}/license', [SuperAdminEmpresaController::class, 'updateLicense']);
    Route::post('empresas/{empresa}/license/devices/{deviceUuid}/revoke', [SuperAdminEmpresaController::class, 'revokeLicenseDevice']);
    Route::post('empresas/{empresa}/license/send-installer', [SuperAdminEmpresaController::class, 'sendInstallerEmail']);
    Route::get('revision-cuentas', [RevisionCuentasController::class, 'show']);
    Route::post('revision-cuentas', [RevisionCuentasController::class, 'store'])->middleware('throttle:10,1');
    Route::get('desktop-releases', [DesktopReleaseController::class, 'index']);
    Route::post('desktop-releases', [DesktopReleaseController::class, 'store'])->middleware('throttle:10,1');
    Route::post('desktop-releases/subir', [DesktopReleaseController::class, 'subir']);
    Route::post('desktop-releases/{release}/publicar', [DesktopReleaseController::class, 'publicar']);
    Route::post('desktop-releases/{release}/retirar', [DesktopReleaseController::class, 'retirar']);
    Route::delete('desktop-releases/{release}', [DesktopReleaseController::class, 'destroy']);
    Route::get('empresas/{empresa}/recargas', [SuscripcionFacturaController::class, 'indexRecargas']);
    Route::post('empresas/{empresa}/facturar-manual', [SuscripcionFacturaController::class, 'facturarManual']);
    Route::post('recargas/{recarga}/facturar', [SuscripcionFacturaController::class, 'facturarRecarga']);

    // Facturas de suscripción (panel superadmin)
    Route::get('facturas', [SuscripcionFacturaController::class, 'indexSuperAdmin']);
    Route::get('facturas/{factura}/xml', [SuscripcionFacturaController::class, 'downloadXmlSuperAdmin']);
    Route::get('facturas/{factura}/pdf', [SuscripcionFacturaController::class, 'downloadPdfSuperAdmin']);
    Route::post('facturas/{factura}/reenviar', [SuscripcionFacturaController::class, 'reenviarSuperAdmin']);
    Route::post('facturas/{factura}/cancelar', [SuscripcionFacturaController::class, 'cancelarSuperAdmin']);

    // Config fiscal del superadmin (para emitir CFDIs de suscripciones)
    Route::get('config-fiscal', [SuperAdminConfigFiscalController::class, 'show']);
    Route::post('config-fiscal', [SuperAdminConfigFiscalController::class, 'update']);
    Route::post('config-fiscal/setup-facturapi', [SuperAdminConfigFiscalController::class, 'setupFacturapi']);
    Route::post('config-fiscal/upload-csd', [SuperAdminConfigFiscalController::class, 'uploadCsd']);
    Route::post('config-fiscal/test', [SuperAdminConfigFiscalController::class, 'test']);
    Route::get('config-fiscal/balance', [SuperAdminConfigFiscalController::class, 'balance']);
    Route::get('config-fiscal/fiscor', [SuperAdminConfigFiscalController::class, 'fiscor']);
    Route::post('config-fiscal/fiscor/conectar', [SuperAdminConfigFiscalController::class, 'conectarFiscor'])->middleware('throttle:10,1');
    Route::delete('config-fiscal/fiscor/{ambiente}', [SuperAdminConfigFiscalController::class, 'desconectarFiscor']);
    Route::delete('config-fiscal/reset', [SuperAdminConfigFiscalController::class, 'reset']);

    // Planes CRUD
    Route::get('planes', [SuperAdminPlanController::class, 'index']);
    Route::post('planes', [SuperAdminPlanController::class, 'store']);
    Route::get('planes/{plan}', [SuperAdminPlanController::class, 'show']);
    Route::put('planes/{plan}', [SuperAdminPlanController::class, 'update']);
    Route::delete('planes/{plan}', [SuperAdminPlanController::class, 'destroy']);
});

// Stripe Webhook — NO auth, verificación por firma
Route::post('webhook/stripe', [WebhookController::class, 'stripe']);

// Camera Agent — autenticado con X-Agent-Token, sin sanctum ni tenant middleware
Route::withoutMiddleware([\App\Http\Middleware\ResolveTenant::class, \App\Http\Middleware\ResolveSucursal::class])
    ->prefix('agent')->group(function () {
        Route::get('config',      [AgentController::class, 'config']);
        Route::post('register',   [AgentController::class, 'register']);
        Route::post('heartbeat',  [AgentController::class, 'heartbeat']);
        Route::get('install.sh',  [AgentController::class, 'installSh']);
        Route::get('install.ps1', [AgentController::class, 'installPs1']);
    });

// Planes públicos — NO auth, para landing page
Route::get('planes', [BillingController::class, 'planesPublicos']);

// CFDI público por UUID — NO auth, para enlaces en WhatsApp
Route::get('cfdi/{uuid}/pdf', [FacturacionController::class, 'downloadPdfPublico']);
Route::get('cfdi/{uuid}/xml', [FacturacionController::class, 'downloadXmlPublico']);
Route::get('cfdi/{uuid}/zip', [FacturacionController::class, 'downloadZipPublico']);

// Mercado Libre OAuth callback (no auth required - ML redirects here)
Route::get('mercado-libre/callback', [MercadoLibreController::class, 'callback'])->name('mercado-libre.callback');

// Mercado Libre webhook (no auth required - ML sends directly)
Route::post('mercado-libre/webhook', [MercadoLibreController::class, 'webhook']);

// Corte compartido por enlace — NO auth, el token es la llave
Route::get('cortes-compartidos/{token}', [CortesController::class, 'verCompartido'])->middleware('throttle:60,1');
Route::get('cortes-compartidos/{token}/pdf', [CortesController::class, 'pdfCompartido'])->middleware('throttle:20,1');
