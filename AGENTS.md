# Ventas POS — Contexto del Proyecto (Backend Laravel)

## Descripción
Sistema de Punto de Venta (POS) completo **multi-tenant**. Cada negocio es una `empresa`; todos los datos están aislados por `empresa_id`.

## Multi-tenant Architecture
- **Tabla**: `empresas` (`id, nombre, slug, email, status`)
- **Columna**: `empresa_id` en todas las tablas de datos: `users, productos, categorias, clientes, ventas, cajas, abonos, proveedores, pagos_proveedores, mercado_libre_config, cotizaciones`
- **Roles**: `empresa_id` en tabla `roles`. Unique por `(name, guard_name, empresa_id)`. Cada tenant tiene sus propios roles.
- **Rol admin**: sagrado — no se puede eliminar. Se crea automáticamente al registrar empresa.
- **Permissions**: globales (sin empresa_id). Seeder los crea una vez.
- **Middleware**: `ResolveTenant` (appended a grupo `api`) — lee `user.empresa_id` y hace `app()->instance('tenant_id', id)`.
- **Global Scopes**: en todos los modelos de datos. Filtra por `empresa_id` cuando `app()->bound('tenant_id')`.
- **Auto-set empresa_id**: modelos tienen evento `creating` que pone `empresa_id = app('tenant_id')` automáticamente.
- **Registro**: `POST /api/register` (público) — crea empresa + admin role (todos los permisos) + user admin → devuelve token.
- **Registro de un paso (2026-07-30)**: `POST /api/register` solo recibe datos de empresa/usuario y siempre inicia trial; no acepta `plan_id`. Sus mensajes de validación deben ser explícitos en español para no devolver claves internas como `validation.unique`.
- **Alta default trial (2026-07-30)**: nuevos tenants ya no deben nacer con `facturacion`, `whatsapp`, `mercado_libre`, `sucursales` ni `ubicaciones`. La fuente de verdad queda en `RegisterController::MODULOS_TRIAL` y `EmpresaController::modulosDefault()`.
- **Catálogo de planes vigente (2026-07-30)**: `Trial` sigue siendo un estado temporal del tenant, no un registro en `planes`. Los planes públicos sembrados por `PlanesSeeder` son `Básico`, `Pro` e `Ilimitado`. Los planes `manual`/personalizados se crean desde superadmin, no salen en `GET /api/planes` y no deben poder contratarse por checkout self-service.
- **Trial desacoplado del plan comercial (2026-07-30)**: `RegisterController` no recibe `plan_id`; la contratación ocurre después. Mientras `plan_estado='trial'`, los límites operativos son propios: `1` sucursal, `1` usuario, `0` timbres CFDI incluidos.
- **Paquetes one-time de timbres (2026-07-30)**: `BillingController::comprarTimbres()` cobra `50 → $149 MXN`, `200 → $549 MXN`, `500 → $1,199 MXN`. Si cambia el precio, actualizar también el selector visible del frontend en `MiPlan.jsx`.
- **Hardening planes/trial (2026-07-30)**: los límites de `1` sucursal / `1` usuario del trial ya no son solo UX; `SucursalController::store()` y `UsuarioController::store()` deben validarlos server-side usando `Empresa::limiteSucursales()` y `Empresa::limiteUsuarios()`.
- **`sin_plan` vencido por default (2026-07-30)**: en producción, `CheckTrial` ya no debe dejar pasar `trial`/`sin_plan` con `plan_vigente_hasta = null`; ese bypass queda solo para `local`/`testing`. Los tenants creados por superadmin nacen con `plan_estado='sin_plan'` y `plan_vigente_hasta=now()` hasta que se les asigne plan.
- **Eliminar plan deja tenant bloqueado (2026-07-30)**: `SuperAdmin\\PlanController::destroy()` debe poner `plan_id=null`, `plan_estado='sin_plan'`, `plan_vigente_hasta=now()`, limpiar `plan_precio_pactado` y desactivar módulos para evitar que una empresa siga operando con acceso comercial huérfano.
- **Registro público con rate limit (2026-07-30)**: `POST /api/register` debe usar `throttle:register` y `RateLimiter::for('register')` con cupos por IP. Si cambia la ruta de registro o se mueve de archivo, preservar este límite para evitar farming de trials.
- **Anti-bot liviano en registro (2026-07-30)**: `RegisterController` valida honeypot `website` y `flow_started_at` para frenar automatizaciones básicas además del rate limit. No venderlo como seguridad fuerte; es una capa complementaria.
- **Fuente de verdad de timbres en billing (2026-07-30)**: `BillingController::miPlan()` debe contar uso mensual desde `timbres_consumo`, no desde `ventas.cfdi_uuid`, para que la UI coincida con la lógica real de bloqueo en `FacturacionController`.
- **Catálogo público self-service (2026-07-30)**: `BillingController::planesPublicos()` debe devolver solo planes `tipo='stripe'`. Aunque exista un plan legacy `gratis` o uno `manual`, no debe aparecer en la landing; el registro ya no muestra planes.
- **Licencia desktop fase 1 (2026-08-04)**: el instalable Windows no debe inventar otro sistema comercial; cuelga de `empresas.plan_estado` y `plan_vigente_hasta`. El backend expone `GET /api/desktop/license`, `POST /api/desktop/license/activate`, `POST /api/desktop/license/deactivate-device` con `auth:sanctum`, y públicas `POST /api/desktop/license/validate` (`license_key + device_uuid`) y `POST /api/desktop/license/activate-device` (`license_key + email + device_uuid...`, ver fase pre-login abajo).
- **Licencia desktop — activación PRE-LOGIN (2026-08-05)**: `DesktopLicenseController::activateByEmail` + `DesktopLicenseService::activateDeviceByEmail` resuelven la empresa por `license_key` (sin sesión) y validan que `email` sea un usuario con rol `admin` de esa empresa. Ruta pública `desktop/license/activate-device` con `throttle:desktop-activate` (limiter nuevo en `AppServiceProvider`, mismo patrón que `register`). Errores devuelven `{message, code}` vía `App\Exceptions\DesktopLicenseException` (tiene `render()` propio) con códigos `invalid_license_key|license_suspended|license_cancelled|license_expired|email_mismatch|max_devices_reached`. `DesktopLicenseService::validateDevice` también devuelve códigos `device_not_registered`/`device_revoked` ahora, en vez del `ValidationException` genérico anterior — el frontend usa esos códigos para forzar reactivación.
- **`licenses.owner_user_id` (2026-08-05)**: nueva columna nullable FK a `users`, `nullOnDelete` (migración `2026_08_05_000001_add_owner_user_id_to_licenses_table`). `License::owner()` (BelongsTo). Se expone como `license.owner: {id,name,email}|null` en `DesktopLicenseService::buildResponse()`. `SuperAdminEmpresaController::updateLicense` acepta `owner_user_id` (valida que pertenezca a la empresa) y nuevo `SuperAdminEmpresaController::usuarios()` + ruta `GET superadmin/empresas/{empresa}/usuarios` lista usuarios de la empresa para el selector del frontend.
- **Modo offline controlado (2026-08-04)**: `DesktopLicenseService` renueva `grace_until` en cada activación/validación usando `DESKTOP_LICENSE_GRACE_HOURS` (default `48`). Si el plan ya no está vigente pero `grace_until` sigue vivo, la licencia responde `resolved_status='grace'` y permite operación temporal.
- **Dispositivos por licencia (2026-08-04)**: una empresa tiene una sola fila en `licenses` y múltiples `license_devices`. `DESKTOP_DEFAULT_MAX_DEVICES` define el tope inicial; si se excede, `activate` responde 422. No duplicar el contador en frontend: la fuente de verdad es backend.
- **Licencia desktop fase 2 (2026-08-04)**: superadmin gestiona la licencia por empresa desde `GET /api/superadmin/empresas/{empresa}/license`, `PUT /api/superadmin/empresas/{empresa}/license` y `POST /api/superadmin/empresas/{empresa}/license/devices/{deviceUuid}/revoke`.
- **Auto-actualización del `.exe` con `electron-updater` (2026-08-08)**: el frontend Electron ahora revisa actualizaciones apuntando a `https://api.eventpos.online/storage/desktop` (provider `generic`, mismo disco que ya servía el instalador manual). `DesktopInstallerController::upload` cambió de aceptar un campo único `installer` a un array `files[]` — el superadmin sube `.exe` + `latest.yml` + `.exe.blockmap` juntos (los 3 los genera `electron-builder` al compilar gracias al `publish` config). `DesktopInstallerService::store()` reemplaza al viejo `replace()`: antes borraba TODO `storage/app/public/desktop/` en cada subida (habría borrado `latest.yml`/`.blockmap` al subir solo el `.exe`), ahora solo borra `.exe` viejos y deja intactos los demás archivos del set de release. `isAllowed()` valida extensión (`exe|yml|yaml|blockmap`) por archivo antes de guardar cualquiera.
- **Envío de instalador desktop por correo (2026-08-05)**: `App\Services\DesktopInstallerService` gestiona el único `.exe` vigente en `storage/app/public/desktop/` (mismo disco/patrón que `ConfiguracionController::uploadLogo()`), sin tabla nueva — deriva `filename/size/uploaded_at` del propio archivo, se queda con el más reciente si hubiera varios. `SuperAdmin\DesktopInstallerController` expone `GET/POST /api/superadmin/desktop-installer` (subida global, no por tenant — el instalador es el mismo binario para todas las empresas). `SuperAdminEmpresaController::sendInstallerEmail` (`POST /api/superadmin/empresas/{empresa}/license/send-installer`, body `{email}`) resuelve la licencia vía `DesktopLicenseService::getOrCreateForEmpresa()`, responde 422 si no hay instalador subido, y encola `App\Mail\DesktopInstallerMail` (patrón de `App\Mail\WelcomeMail`: Mailable moderno `envelope()`/`content()`, mailer global vía `Mail::to()->queue()`). **No usa `EnviaCorreosTrait`** — ese trait exige `tenant_id` resuelto vía middleware y este envío lo dispara superadmin sin contexto de tenant. Vista `resources/views/emails/desktop-installer.blade.php` extiende `emails.layout` (mismo wrapper que `welcome.blade.php`).
- **Controles administrativos desktop (2026-08-04)**: `updateLicense` solo cambia `status` (`active`, `suspended`, `cancelled`) y `max_devices`. `revokeLicenseDevice` desactiva un equipo existente sin borrar historial; la app instalada debe volver a activarse si quiere regresar.
- **Electron bootstrap contract (2026-08-04, actualizado 2026-08-05)**: el shell de escritorio ahora activa el equipo ANTES del login vía `POST /api/desktop/license/activate-device` (público); `POST /api/desktop/license/activate` (con sesión) queda como fallback legado, ya no es el flujo normal. Ambos esperan recibir `license.resolved_status`, `access.allowed`, `license.key`, `license.grace_until`, `license.owner` y límites. Mantener estable ese shape para no romper el instalable.
- **Desktop validate contract (2026-08-04)**: el frontend/Electron ya usa también `POST /api/desktop/license/validate` para refresco periódico. Esa ruta debe seguir aceptando `license_key`, `device_uuid` y `fingerprint`, y responder el mismo shape base de licencia que `activate`.
- **Activación desktop manual (2026-08-04)**: toda licencia nueva nace con `status='suspended'`, tanto por `DesktopLicenseService::getOrCreateForEmpresa()` como por default de la tabla. `activate` debe responder el estado bloqueado sin crear `license_devices`; solo superadmin puede cambiarla a `active`.
- **Suspensión en vivo (2026-08-04)**: el frontend revalida cada 60 segundos y al recuperar foco. `validate` debe resolver `suspended` antes que plan/gracia para bloquear una sesión abierta sin reiniciar y nunca devolver un motivo viejo de límite de equipos.
- **Primera activación pendiente (2026-08-04)**: una licencia nueva suspendida responde con llave pero `device=null`. El frontend continúa llamando `activate` hasta que superadmin cambie el estado a `active`; recién después de vincular el equipo pasa a `validate`.
- **Sin tipo gratis nuevo (2026-07-30)**: `SuperAdmin\\PlanController` y el frontend de superadmin ya no deben permitir crear/editar planes `tipo='gratis'`. El modelo comercial vigente es `trial` como estado temporal + planes `stripe` y `manual`.
- **Webhook Stripe idempotente (2026-07-30)**: `WebhookController` registra `event_id` en `stripe_webhook_events` y debe ignorar duplicados. Esto evita dobles recargas de timbres o activaciones repetidas cuando Stripe reintenta eventos.
- **Comando de saneamiento producción (2026-07-30)**: `php artisan billing:audit-production` reporta planes legacy `gratis`, empresas `sin_plan/trial` con módulos activos o sin vigencia y planes manuales con Stripe IDs. Con `--apply` corrige solo inconsistencias seguras.
- **Permisos sensibles cerrados (2026-07-30)**: setup/upload/test de facturación CFDI ahora requieren `can:gestionar facturacion`. Las mutaciones de Mercado Libre (publicar, sync, pausar, unlink, kits, importar) requieren `can:gestionar mercado libre`; `can:ver mercado libre` queda para lecturas.
- **Seeder crítico**: `database/seeders/DatabaseSeeder.php` debe llamar `PlanesSeeder::class`. Si se corre `php artisan migrate:fresh --seed` sin esa línea, el catálogo público queda vacío aunque `PlanesSeeder.php` esté correcto.
- **Login/Me**: response incluye `empresa: { id, nombre, slug }`.
- **Configuración**: archivo por tenant `storage/app/configuracion_{empresa_id}.json`, cache key `ventas_configuracion_{empresa_id}`, logo en `storage/app/public/config/{empresa_id}/`.
- **WhatsApp Business**: la UX pública vive en `config.whatsapp`, pero las credenciales técnicas de Meta NO deben guardarse ni devolverse en ese JSON; van en `whatsapp_configs`.
- **MercadoLibreService**: constructor tiene try/catch para no fallar si tabla no existe (ej. durante migrate:fresh).
- **Folio ventas**: unique por `(empresa_id, folio)`. Se genera con `withoutGlobalScope('tenant')` filtrando por empresa.

### Archivos clave del tenant
- `app/Models/Empresa.php` — modelo tenant
- `app/Http/Middleware/ResolveTenant.php` — middleware
- `app/Http/Controllers/Api/RegisterController.php` — registro público
- `database/migrations/2026_05_11_000001_create_empresas_table.php`
- `database/migrations/2026_05_11_000002_add_empresa_id_to_tables.php`
- `database/migrations/2026_05_11_000003_add_empresa_id_to_roles_table.php`

### Reglas críticas para código nuevo
- Todo modelo nuevo que sea datos de un negocio: agregar `empresa_id` en fillable + global scope + creating event (copiar patrón de Producto.php).
- Al crear usuarios en UsuarioController: el rol se busca por `empresa_id` y `name` (no solo por name).
- No usar `Role::pluck('name')` sin filtrar por empresa_id.
- Ruta de registro NO debe estar dentro del grupo `auth:sanctum`.

## WhatsApp Business (2026-06-05)
- Tabla nueva: `whatsapp_configs`
- Modelo: `app/Models/WhatsAppConfig.php`
- Servicio: `app/Services/WhatsAppService.php`
- Controlador: `app/Http/Controllers/Api/WhatsAppController.php`
- Modelo vigente: `empresa + sucursal con fallback`
- Endpoints:
  - `POST /api/whatsapp/connect`
  - `POST /api/whatsapp/complete`
  - `POST /api/whatsapp/test`
  - `POST /api/whatsapp/disconnect`
- `connect` puede devolver `embedded_signup` con `app_id`, `config_id`, `redirect_uri` y `api_version` para lanzar `Facebook Login for Business` desde frontend.
- `complete` cierra la conexión técnica cuando el onboarding embebido devuelve `code` o `access_token`, más `phone_number_id` y opcionalmente `waba_id`.
- `ConfiguracionController::show()` hidrata `config.whatsapp` con estado público desde `whatsapp_configs`, pero nunca expone `access_token`, `phone_number_id` ni `whatsapp_business_account_id`.
- `config.whatsapp` solo guarda UX y automatizaciones; si la sucursal tiene override se mezcla sobre la empresa y si no, hereda.
- `whatsapp_configs` guarda la conexión técnica real por empresa o por sucursal: `empresa_id`, `sucursal_id nullable`, `phone_number_id`, `whatsapp_business_account_id`, `access_token`, `status`, `last_error`.
- `disconnect` en scope sucursal elimina el override y hace que la sucursal vuelva a heredar el número general.
- Config adicional requerida en `.env`: `WHATSAPP_APP_SECRET` y `WHATSAPP_LOGIN_CONFIGURATION_ID`.
- Aunque `connect` soporta Embedded Signup, también acepta conexión manual enviando `phone_number_id`, `whatsapp_business_account_id` y `access_token` en el mismo endpoint para apps que aún no son Tech Provider/BSP.
- **Doble proveedor WhatsApp (2026-07-02)**: `empresas.whatsapp_provider` decide el motor por tenant (`cloud_api`, `baileys`, `disabled`). El módulo `whatsapp` solo controla acceso/visibilidad. Superadmin lo cambia desde el frontend en Empresas.
- **Baileys MVP**: `app/Services/BaileysWhatsAppService.php` llama al microservicio Node `whatsapp-baileys/` con `WHATSAPP_BAILEYS_URL` y `WHATSAPP_BAILEYS_TOKEN`. Nuevas rutas: `GET /api/whatsapp/qr` y `GET /api/whatsapp/status`. Laravel sigue siendo la única fachada pública; el frontend no habla directo con Node.
- **Tickets de venta manuales (2026-07-30)**: se eliminó `SendVentaTicketToWhatsApp`; `VentaCompletada` ya no envía WhatsApp. `auto_send_ticket` funciona como permiso/preferencia para mostrar la opción y `VentaController@enviarWhatsApp` realiza el único envío explícito.
- **Bug resuelto provider visible**: `ConfiguracionController::attachWhatsAppConfig()` usa `empresas.whatsapp_provider` como fuente de verdad y solo hidrata datos técnicos cuando `whatsapp_configs.provider` coincide. No reintroducir el override desde la fila técnica.
- **Bug resuelto QR inicial**: `WhatsAppController@qr` arranca/crea sesión Baileys si no existe fila `whatsapp_configs` compatible y el provider activo es `baileys`. No volver al error de sesión Baileys inexistente para tenants ya configurados en superadmin.
- **Bug resuelto estado Baileys post-QR (2026-07-03)**: `GET /api/whatsapp/status` actualiza `config.whatsapp` y debe limpiar campos derivados (`empresa_default`, `inherits_from_empresa`, `scope_mode`) antes de persistir. `ConfiguracionController` también debe descartarlos al guardar, porque son solo datos resueltos para la UI.
- **Bug resuelto QR conectado (2026-07-03)**: `WhatsAppController@qr` no debe confiar solo en `whatsapp_configs.status === connected`; debe consultar Node y persistir el estado real antes de decidir si hay QR o sesión conectada.
- **Bug resuelto sesión Baileys rota (2026-07-03)**: `whatsapp-baileys/src/server.js` limpia la sesión local y genera QR nuevo cuando credenciales guardadas fallan con `Connection Failure`. `WhatsAppController@qr` persiste el status devuelto por Node (`qr_pending`/`connected`) en `config.whatsapp`.
- **Bug resuelto QR con varios clics (2026-07-30)**: una solicitud explícita de QR recupera en la misma llamada sesiones guardadas que cierren como `disconnected` o `reconnecting`, borrando solo las credenciales inválidas y esperando el QR nuevo. `connectBaileys` responde con el estado real y nunca anuncia `qr_pending` si no recibió QR.
- **Bug resuelto timeout envío Baileys (2026-07-03)**: `whatsapp-baileys/src/server.js` usa `startingSessions` para no abrir sockets paralelos, captura `unhandledRejection`/`uncaughtException` y envuelve `sendMessage` con timeout controlado. `BaileysWhatsAppService` sube timeout HTTP a 60s.
- **Bug resuelto número México Baileys (2026-07-03)**: `BaileysWhatsAppService::normalizePhone()` usa `521` para números MX de 10 dígitos. `whatsapp-baileys/src/server.js` resuelve el destinatario con `socket.onWhatsApp()` probando candidatos `521...` y `52...` antes de enviar.
- **Fix JID México Baileys (2026-07-03)**: para evitar chats duplicados, Baileys debe priorizar `52 + 10 dígitos` sobre `521 + 10 dígitos`. `521` queda solo como fallback si `onWhatsApp()` no encuentra la variante `52`.
- **Prioridad entrega MX Baileys (2026-07-03)**: no forzar `52...@s.whatsapp.net` si `onWhatsApp()` reconoce `521...`; forzar `52` puede dejar mensajes en `PENDING` sin entrega. Priorizar el JID confirmado por WhatsApp aunque visualmente pueda abrir/usar otro chat.
- **Confirmación real Baileys (2026-07-03)**: Node no debe reportar éxito con `SERVER_ACK`; eso solo confirma servidor, no entrega al teléfono. Esperar `DELIVERY_ACK`, `READ` o `PLAYED`; si se queda en `PENDING/SERVER_ACK`, Laravel debe devolver error al usuario. Si `onWhatsApp()` devuelve `lid`, usar ese `lid` como destino preferente.
- **Enlaces Baileys compatibles (2026-07-30)**: tickets, cotizaciones, pedidos y facturas se envían como texto normal con URL visible y `linkPreview` manual (`canonical-url`/`matched-text`) para ofrecer una tarjeta tocable aunque el cliente no autodetecte una IP local. No usar `viewOnceMessage` ni `interactiveMessage.nativeFlowMessage`: algunos clientes los muestran como “visualización única”.
- **URL pública de tickets WhatsApp (2026-07-30)**: configurar `WHATSAPP_PUBLIC_URL` con el origen HTTPS público del backend, sin `/api`. Los mensajes de texto por QR no admiten enlaces ocultos; la URL debe permanecer visible para ser clicable. `localhost` no funciona desde el teléfono.
- **Teléfono explícito en envíos (2026-07-30)**: si una petición WhatsApp incluye `telefono`, ese valor tiene prioridad sobre el guardado y debe actualizar al cliente relacionado. Cotizaciones también persisten `telefono_cliente`. Aplica a tickets, cotizaciones, pedidos, CFDI y recordatorios.
- **Decisión final de cotizaciones (2026-07-30)**: `aceptada`, `rechazada` y `vencida` son estados terminales desde el enlace público. Reenviar por WhatsApp no cambia el estado ni reactiva botones. Aceptar/rechazar usa `DB::transaction()` + `lockForUpdate()` para impedir decisiones concurrentes y pedidos duplicados.
- **Reapertura por administrador (2026-07-30)**: `CotizacionController@update` permite pasar `rechazada`/`vencida` a `borrador` o `enviada` y rota `ticket_token` con `Str::random(48)`. El enlace anterior queda inválido y la nueva decisión requiere reenviar el enlace. `aceptada` no puede cambiar de estado.
- **Loading de decisión pública (2026-07-30)**: al enviar Aceptar/Rechazar, `cotizacion_publica.blade.php` muestra un overlay de carga de pantalla completa, bloquea ambos botones y restaura el estado en `pageshow`. Mantener el `confirm()` antes del submit.
- **Teléfono en pedidos ligados (2026-07-30)**: `PedidoController@index` debe cargar `cliente:id,nombre,email,telefono`. Si solo selecciona ID/nombre, el modal WhatsApp reconoce al cliente pero no puede precargar su número, especialmente en pedidos creados al aceptar cotizaciones.
- **Flujo igual por tipo de pago (2026-07-30)**: efectivo, tarjeta y crédito requieren confirmación manual del teléfono antes de enviar. El contenido se construye con `VentaTicketWhatsAppMessage`; no existe un camino automático para ningún tipo de venta.
- **Saludo de ticket sin nombre (2026-07-30)**: `buildTicketContent()` recorta el nombre comercial. Si queda vacío usa “¡Gracias por tu compra!” y nunca genera “en !”.
- **UX cliente WhatsApp QR (2026-07-03)**: el backend mantiene `provider=baileys` internamente, pero la UI del cliente no debe exponer ese proveedor ni términos de infraestructura. La compatibilidad con Cloud API debe mantenerse separada y sin regresiones.
- **POS ticket WhatsApp (2026-07-03)**: `VentaController@enviarWhatsApp` debe preferir `telefono` del payload aunque venga `cliente_id` y rechazar teléfonos con menos de 10 dígitos. Evita falsos enviados cuando el cliente tiene un teléfono incompleto guardado.
- **Estado real Baileys al enviar (2026-07-03)**: `WhatsAppService::isConnected()` no debe confiar solo en `whatsapp_configs.status` para Baileys. Siempre consulta `whatsapp-baileys /status`, actualiza `whatsapp_configs`, sincroniza `config.whatsapp` y limpia cache (`ventas_configuracion_*`, `ventas_config_sucursal_*`). Así el POS no muestra/enruta como conectado una sesión caída con `Connection Failure`.
- **Docker local Baileys (2026-07-30)**: el compose principal incluye `whatsapp-baileys` con Node 20, healthcheck, sesiones persistentes y `restart: unless-stopped`. Levantar con `docker compose up -d --build whatsapp-baileys` y configurar Laravel con `WHATSAPP_BAILEYS_URL=http://whatsapp-baileys:3025`; no mantener un `npm run dev` manual dentro de `ventas-app`.
- **Runbook de producción (2026-07-30)**: `deploy/PRODUCTION_RELEASE.md` documenta el despliegue completo. En el servidor sin Laravel en Docker, Baileys usa su compose independiente y Laravel apunta a `http://127.0.0.1:3025`. Nunca ejecutar `migrate:fresh`; respaldar DB y volumen de sesiones antes del release.
- **Módulos fijos por plan (2026-07-30)**: `PlanesSeeder` excluye Cámaras de todos los planes, agrega WhatsApp a Pro e Ilimitado y sincroniza empresas activas con planes Stripe existentes. Planes manuales conservan su configuración, salvo que Cámaras se desactiva globalmente. Trial y defaults de empresa no incluyen Cámaras ni WhatsApp.
- `POST /api/whatsapp/test` primero intenta texto libre y, si Meta bloquea por la ventana de 24 horas, reintenta con la plantilla `hello_world` para que el número de prueba de Meta siga siendo útil durante desarrollo.
- Envío de tickets: `POST /api/ventas/{id}/enviar-whatsapp` valida `auto_send_ticket`, teléfono y conexión efectiva. Puede recibir `{ telefono }` o `{ cliente_id, telefono }`.
- **Nombre en recordatorios de pago (2026-07-30)**: `ClienteController@recordarPagoWhatsApp` usa solo `nombre_comercial` efectivo de sucursal/empresa mediante `resolveConfiguredBusinessName()`, nunca el `display_name` técnico de la sesión. `PaymentReminderWhatsAppMessage` omite por completo el separador y nombre cuando no hay nombre comercial.

## Stack
- **Framework**: Laravel 13 (PHP 8.3)
- **Base de datos**: MySQL 8.0 (via Docker)
- **Auth**: Laravel Sanctum (API tokens)
- **Roles/Permisos**: Spatie Laravel Permission v7
- **Cache/Queue/Session**: Redis
- **Correo dev**: Mailpit
- **Contenedor**: Docker (PHP-FPM + Nginx)

## Infraestructura Docker
- **API**: http://localhost:8080
- **MySQL**: localhost:3307 (usuario: root, contraseña: 12345678, DB: ventas)
- **Redis**: localhost:6380
- **Mailpit UI**: http://localhost:8026

## Comandos clave
```bash
make up          # Levantar contenedores
make down        # Bajar contenedores
make setup       # up + composer install + migrate + seed
make sh          # Shell dentro del contenedor app
make artisan     # Correr artisan dentro del contenedor
make migrate     # Correr migraciones
make seed        # Correr seeders
make fresh       # migrate:fresh --seed
```

## Regla de mantenimiento de contexto (OBLIGATORIA)
- **Todo cambio relevante DEBE documentarse en `CLAUDE.md` y `AGENTS.md` antes de cerrar la tarea.** Sin excepción.
- Si el cambio afecta backend y frontend, actualizar también los archivos equivalentes en `../ventas-frontend/`.
- Documentar: bug fixes con causa raíz, nuevos endpoints, cambios de arquitectura, decisiones que evitan regresiones, integraciones externas, auth, rutas, permisos, storage, imágenes, validaciones.
- No documentar: cambios triviales de estilos, refactors internos sin impacto en otros módulos.

## Módulo Pedidos
- Tabla `pedidos`: `empresa_id, folio (PED-XXXX), cotizacion_id, cliente_id, nombre_cliente, email_cliente, vendedor_id, fecha, fecha_entrega, status, subtotal, descuento, impuesto_pct, total, notas, softDeletes`
- Tabla `pedido_items`: `pedido_id, producto_id, descripcion, cantidad, precio_unitario, descuento, subtotal`
- Tabla `cotizaciones` tiene `pedido_id` para rastrear la conversión
- Status: `pendiente | confirmado | en_proceso | enviado | entregado | cancelado`
- No se puede eliminar en status `enviado` o `entregado`
- No se puede editar en status `entregado`
- Permisos: `ver pedidos`, `gestionar pedidos`
- `POST /cotizaciones/{id}/convertir-pedido` → crea Pedido desde Cotización, marca `cotizacion.pedido_id`

## Rutas API principales (prefijo /api)
```text
POST   /auth/login
POST   /auth/logout
GET    /auth/me
GET    /productos
POST   /productos
GET/PUT/DELETE /productos/{id}
GET    /productos/buscar?q=...
GET/POST /categorias
GET    /caja/actual
POST   /caja/abrir
POST   /caja/cerrar
GET    /caja/cortes
GET/POST /ventas
POST   /ventas/{id}/cancelar
GET    /ventas/{id}/ticket
POST   /ventas/{id}/imprimir-termico
```

## Integración Mercado Libre
- Controlador: `app/Http/Controllers/Api/MercadoLibreController.php`.
- Servicio: `app/Services/MercadoLibreService.php`.
- Modelos/tablas: `mercado_libre_config`, `producto_meli`, `App\Models\MercadoLibreConfig`, `App\Models\ProductoMeli`.
- Rutas principales bajo `/api/mercado-libre/*` están dentro de `auth:sanctum` y permisos; al probar por ngrok se requiere `Authorization: Bearer ...`.
- Categorías: `GET /site-categories`, `GET /categories?q=...`, `GET /categories/{categoryId}/children`, `GET /categories/{categoryId}`, `GET /categories/{categoryId}/attributes`.
- Algunas respuestas públicas de ML pueden fallar sin token; el servicio usa token cuando está disponible.
- Para hijos de categoría, si `/categories/{id}/children` viene vacío, usar fallback a `/categories/{id}` y `children_categories`.
- Atributos requeridos: antes de publicar, validar contra `/categories/{categoryId}/attributes` los tags `required` y `catalog_required`. Ejemplo: `MLM189045` exige `BRAND` y `MODEL`.
- Publicación: no aceptar URLs públicas para fotos. Las imágenes deben estar en `storage/app/public/productos` y subirse directo a Mercado Libre con `POST /pictures/items/upload`; usar el `id` retornado en `pictures`.
- La subida de imágenes a ML puede responder `201 Created`; considerar cualquier respuesta `2xx` con `id` como éxito.
- Validar imágenes de producto en Laravel con mínimo 500x500 px; ML recomienda 1200x1200 px y máximo 10 MB.
- Al editar un producto ya publicado, `ProductoController@update` intenta sincronizar datos editables con Mercado Libre mediante `MercadoLibreService::syncProductData`: precio, stock y fotos.
- `productInfo()` consulta el item vivo en ML, actualiza status local y devuelve `sub_status` para explicar pausas/revisión en frontend.

## Credenciales de prueba
- No hay usuarios pre-seeded. Registrar empresa en `POST /api/register` o desde `/register` en el frontend.
- El seeder solo crea los permisos globales (no roles ni usuarios).

## Módulo Proveedores
- `app/Models/Proveedor.php`: `$table = 'proveedores'` OBLIGATORIO (sin esto Laravel busca "proveedors")
- `app/Http/Controllers/Api/ProveedorController.php`: CRUD estándar, destroy bloquea si tiene productos
- Permisos: `ver proveedores`, `gestionar proveedores`
- Relación: `Producto belongsTo Proveedor` via `proveedor_id nullable`
- `ProductoController` incluye `proveedor` en todos los `with([...])`

## Regla crítica: nombres de tabla en español
Siempre declarar `protected $table = 'nombre_plural_correcto'` en modelos con nombre en español.
Ejemplos donde Laravel falla: Proveedor→proveedors, Almacen→almacens, Imagen→imagenes-falla.
Siempre verificar que la tabla en migration y `$table` del model coincidan.

## Patrón: nuevo módulo backend
1. Migration + softDeletes para entidades principales
2. Model: `$table` explícito, `$fillable`, `$casts`, relaciones
3. Controller: index(busqueda q), store, show, update, destroy(guard), toggle
4. Rutas agrupadas por permiso en `api.php`
5. RolesSeeder: permisos al array global + asignar a roles

## Bug resuelto: precio_compra vs costo en productos
- Causa: migration renombró columna `costo` → `precio_compra` pero modelo/controllers seguían usando `costo`.
- Fix modelo: `$fillable`/`$casts` usan `precio_compra`; `getCostoAttribute()` como alias.
- Fix `ProductoController`: eliminar bloque `precio_compra→costo` mapping.
- Fix `VentaController`: `costo_unitario => $producto->precio_compra ?? 0`.
- Síntomas: "Unknown column 'costo'" al editar producto + "costo_unitario cannot be null" al hacer venta.

## Módulo Cortes — endpoint pendiente
- Frontend llama `POST /api/cortes/{id}/imprimir-termico` para impresión térmica por red/USB.
- Body: `{ ancho_papel, impresora_ip, impresora_puerto, conexion_tipo, dispositivo_usb, impresora_nombre }`.
- Implementar en `CortesController@imprimirTermico` — mismo patrón que `VentaController@imprimirTermico`.
- `conexion_tipo === 'webusb'` nunca llega al backend (el frontend lo maneja directamente vía WebUSB API).

## Multi-sucursal: tablas con empresa_id + sucursal_id
- `cotizaciones`: empresa_id + sucursal_id → migration `2026_05_15_100001`. Unique anterior `folio` cambiado a `(empresa_id, folio)`.
- `pagos_proveedores`: empresa_id + sucursal_id → misma migration.
- `pedidos`: ya tenía empresa_id, se agrega sucursal_id → misma migration.
- **IMPORTANTE**: Sin correr esta migration, cotizaciones/pedidos/pagos-proveedores dan 500 porque `applySucursalScope` usa `where('sucursal_id', ...)` que no existe.
- `CortesController`: todas las queries raw ahora filtran por `empresa_id` (tenant) y `sucursal_id`.

## Módulo Facturación CFDI 4.0 — Multi-PAC (2026-06-17)

### Arquitectura
- **`app/Services/Pac/PacContract`** (interface): `key, setup, subirCsd, crearFactura, descargarXml, descargarPdf, cancelarFactura, test`
- **`app/Services/Pac/FacturapiPac`**: envuelve `FacturapiService`, `tax_included:true`
- **`app/Services/Pac/FacturamaPac`**: Basic Auth global (`FACTURAMA_USER/PASSWORD`), una cuenta, cada tenant = emisor por RFC. Des-IVAr por ítem (`precio / (1+tasa)`), `TaxObject:'02'`, desglose explícito de IVA. Facturama NO acepta `tax_included`.
- **`app/Services/Pac/PacManager::for(?Empresa)`**: resuelve PAC por `empresa.pac_provider` (default `'facturama'`)
- **`app/Models/TimbreConsumo`**: ledger atómico de timbres — fila por timbre exitoso
- **`FacturacionController`**: helpers `pac()`, `emisorCtx()`, `buildNormalizedInvoice()`. Créditos con `DB::transaction` + `lockForUpdate` + conteo desde `timbres_consumo`

### Columnas nuevas / renombradas (migraciones `2026_06_17_*`)
- `empresas.pac_provider` string default `'facturama'` — controlado por superadmin
- `ventas.cfdi_pac_id` (renombrado de `cfdi_facturapi_id`) + `ventas.cfdi_pac` (qué PAC timbró)
- Tabla `timbres_consumo`: `empresa_id, sucursal_id, venta_id, pac, uuid, created_at`

### Reglas críticas
- Descarga PDF / cancelación: usa `venta->cfdi_pac` para resolver PAC aunque el tenant cambie de PAC después.
- Timbre extra: decrementar `timbres_extra` SOLO tras timbrado exitoso (dentro del transaction, fuera del PAC call).
- `SuperAdmin\EmpresaController::update` acepta `pac_provider` (`in:facturapi,facturama`).

### `.env` necesario
```
FACTURAMA_USER=...
FACTURAMA_PASSWORD=...
FACTURAMA_SANDBOX=true
```

### Migraciones a correr en producción
```
php artisan migrate --force
```
(3 migraciones de fecha `2026_06_17_000001/2/3`)

## Planes — periodicidad (2026-08-07)
- `planes.periodicidad` (`mensual` default | `unico`) nueva, solo aplica a `tipo='manual'`. `Plan::esPagoUnico()`. Frontend (`MiPlan.jsx`, `Empresas.jsx` superadmin) muestra "(pago único)" en vez de "/mes" cuando corresponde. Correo de soporte en emails/UI cambiado de `soporte@eventpos.online` a `c.lira.prz@gmail.com`.

## Estado del proyecto
- [x] Estructura base Laravel 13
- [x] Docker configurado (puertos separados del proyecto salon)
- [x] Migraciones completas del esquema POS
- [x] Modelos con relaciones y fillable
- [x] Auth con Sanctum
- [x] Roles con Spatie (admin, supervisor, cajero)
- [x] Seeders con usuarios y permisos base
- [x] Rutas API definidas
- [x] Controllers con lógica completa para ventas
- [x] Generación e impresión de tickets térmicos (mike42/escpos-php)
- [x] Módulo Proveedores (CRUD + relación con productos)
- [x] CortesController filtra por empresa_id + sucursal_id
- [ ] Reportes (pendiente)
- [ ] `POST /api/cortes/{id}/imprimir-termico` (pendiente — frontend ya lo llama)

## WhatsApp producción — hardening (2026-07-30)
- Todas las rutas de conexión y envío requieren `module:whatsapp` y `throttle:whatsapp`; ocultar la UI no es suficiente.
- Los `cliente_id` usados para envíos se resuelven siempre con el global scope del tenant. No usar `Cliente::withoutGlobalScopes()` en estos flujos.
- Laravel puede correr nativo y únicamente Baileys en Docker con `whatsapp-baileys/compose.production.yml`. El puerto host queda en `127.0.0.1:3025`, el token interno es obligatorio y las sesiones viven en el volumen `baileys-sessions`.
- `whatsapp-baileys/sessions/` y `whatsapp-baileys/node_modules/` están fuera de Git. Si una sesión llegó al repositorio, se debe desvincular desde el teléfono y sanear también el historial remoto.
- Node valida `session_key`, ofrece `/health`, reconecta con backoff, limpia credenciales inválidas/logout y atiende `SIGTERM/SIGINT`.
- `auto_send_ticket` es opt-in (`false` por defecto). El listener en cola tiene tres intentos y deduplicación por empresa/venta; requiere un worker permanente `php artisan queue:work`.
- Los cinco flags `auto_send_*` también actúan como habilitación del tipo de envío. Si el flag está apagado, frontend oculta la acción y backend rechaza el endpoint con `422`; ocultar el botón no es suficiente.
- `WhatsAppController::connect()` no acepta ni persiste `auto_send_*`. Cada check se actualiza de forma individual mediante `PUT /api/configuracion`; conectar o generar QR no debe producir guardados laterales de preferencias.

## Puntos de lealtad (2026-08-17)
- No es módulo de plan — siempre incluido, el negocio lo activa/desactiva por su cuenta desde Configuración. No agregar gate `can:` ni entrada en `modulosDefault()`/`MODULOS_TRIAL`.
- Config vive en `configuraciones.config->loyalty`, agregada a `EMPRESA_SECTIONS` en `ConfiguracionController` — a nivel empresa (el saldo de puntos ya es por `Cliente::empresa_id`, no por sucursal). Shape: `{ activo, modo: 'total'|'producto', monto_por_punto, puntos_otorgados, valor_punto }`.
- `app/Services/LoyaltyService.php` centraliza el cálculo: `calcularPuntosGanados()`, `calcularDescuentoPuntos()` (solo valida/calcula), `registrarGanados()`/`aplicarCanje()` (mutan saldo + ledger).
- Tablas nuevas: `loyalty_transactions` (ledger append-only, `type` earned/redeemed/adjusted), `clientes.points_balance`/`lifetime_points` (contadores denormalizados, en sync con el ledger dentro de la misma transacción SQL), `productos.puntos_por_unidad` (override opcional para modo `producto`), `ventas.puntos_ganados`/`puntos_canjeados`.
- Canje es de un solo paso, sin QR: frontend manda `puntos_canjeados` en `POST /api/ventas`, se valida/descuenta/registra dentro de la misma `DB::transaction` que crea la venta. `VentaController@cancelar` revierte todo (ganados y canjeados) con un registro `adjusted`, clamp a 0.
- `GET /api/clientes/{id}/puntos` — saldo + historial, mismo permiso `can:ver clientes`.
- QR de canje real queda pendiente para cuando exista módulo de tienda online — patrón investigado en el proyecto hermano `pos-fenicia` (doble QR: identidad autofirmada HMAC + canje opaco con reserva en dos fases).
- **Bug resuelto: puntos no prorrateados (2026-08-19)**: fórmula corregida a `floor(total*puntos_otorgados/monto_por_punto)` en vez de `floor(total/monto_por_punto)*puntos_otorgados` — la versión vieja daba 0 puntos en compras menores al umbral completo (ej. $20 con regla "100→10" no daba nada). Ahora acredita proporcional, igual que apps de lealtad reales.
- **Ticket WhatsApp con puntos (2026-08-19)**: `VentaTicketWhatsAppMessage::build($venta, $businessName, $cliente)` — tercer parámetro es siempre `$venta->cliente` (no el `cliente_id` opcional que el cajero puede pasar solo para redirigir el envío a otro teléfono). Si la venta ganó o canjeó puntos, el mensaje incluye puntos canjeados, puntos ganados y saldo disponible actual.

## PAC CFDI Express — PAC por defecto (2026-10-07)
- `app/Services/Pac/CfdiExpressPac.php` implementa `PacContract` contra `https://api.cfdi.express/v1` (OpenAPI público en `/openapi.json`). `PacManager::DEFAULT = 'cfdi_express'`; `PacManager::make(null|desconocido)` y `PacManager::for()` caen a CFDI Express. `PacManager::PROVIDERS` es la lista válida usada en las validaciones de `EmpresaController` y `ConfigFiscalController` — agregar ahí cualquier PAC nuevo.
- **Una sola cuenta nuestra** con saldo prepago central (~$1 MXN/timbre). Cada emisor (tenant o EventPOS) es un *merchant* de esa cuenta, resuelto **por RFC** (`GET /merchants` paginado, cacheado 24h en `cfdi_express_merchant_{modo}_{RFC}`); `setup()`/`subirCsd()` lo crean si no existe. No se guarda el CSD localmente, va directo a `POST /merchants/{id}/csd` (409 → `PUT` para reemplazar) y luego se hace `PATCH legalName` con el CN del certificado (el SAT exige que coincida).
- **Modo global**: `CFDI_EXPRESS_MODE=test|live` + `CFDI_EXPRESS_TEST_KEY`/`CFDI_EXPRESS_LIVE_KEY` en `.env` (`config/services.php → cfdi_express`). El tenant no elige ambiente (la UI nunca lo expuso; `config.facturacion.ambiente` quedaba siempre en sandbox). `pac_id` se guarda como `"{modo}:{invoiceId}"` para que descargas/cancelación usen la key correcta aunque cambie el modo.
- Timbrado: precios con IVA (`pricesIncludeTax=true`), CFDI Express calcula impuestos. `ivaRate` solo acepta 0/0.08/0.16 (se normaliza). Público en general manda `receiver.zip = CP del emisor`, `S01` e `informacionGlobal` (periodicidad 01, mes/año actual) — obligatorio en CFDI 4.0. `referencia` (folio de venta / id de Stripe) va como `folio` visible.
- **Idempotencia**: `Idempotency-Key = 'cfdi-' . sha1(payload)`. Mismo cuerpo → misma key → un reintento tras timeout no timbra doble. Por eso el payload NO incluye el `folio_actual` local (cambia en cada intento) sino la `referencia` estable. Si el usuario corrige datos del receptor, el cuerpo cambia y genera key nueva (evita el 422 por reuso de key).
- Respuestas asíncronas: `202 stamping` → polling a `GET /invoices/{id}` (máx 25s). XML/PDF se generan después del timbre: `downloadFile()` espera `files.status=ready` y baja el URL firmado (15 min). `crearFactura()` intenta traer el XML hasta 15s; si no, `downloadXml` lo trae y guarda después. El PDF es el que genera CFDI Express.
- Errores: `402/insufficient_credits` → mensaje genérico al tenant (“contacta a soporte”) + `Log::critical` (el saldo es nuestro, no del tenant). 409 → timbrado en curso. 429/503 con mensaje claro. `sat_rejected` muestra el `detail` del SAT.
- Cancelación: `POST /invoices/{id}/cancel` (motivo 01 exige `folioSustitucion`). Si responde `cancel_pending`, la venta queda `cfdi_status='cancellation_requested'` (el frontend ya lo pinta como “Cancelación pendiente”), no `cancelado`. La conciliación final llegará con webhooks (pendiente).
- Descargas públicas (`/api/cfdi/{uuid}/zip|pdf|xml`) usan `PacManager::make($venta->cfdi_pac ?: $empresa->pac_provider)`: siempre el PAC que emitió, no el actual de la empresa.
- Lado admin (EventPOS factura suscripciones/recargas): `fiscal_pac_provider` default CFDI Express. `SuscripcionFacturaController::solicitar()` ya no está amarrado a Facturapi: si el PAC no es Facturapi usa `solicitarConPac()` (mismo `PacContract`). Las descargas de factura de suscripción del tenant usan el PAC guardado en `cfdi_pac`. `ConfigFiscalController::setupFacturapi()` con CFDI Express registra a EventPOS como merchant. `GET /api/superadmin/config-fiscal/balance` expone el saldo central.
- Migración `2026_10_07_000001_default_pac_provider_cfdi_express`: default de `empresas.pac_provider` → `cfdi_express`, todas las empresas existentes pasan a ese PAC, `fiscal_pac_provider = cfdi_express` y `fiscal_csd_subido = false` (EventPOS debe volver a registrar emisor y subir CSD).
- `FacturacionController::setup()` ahora trata a todos los PAC no-Facturapi igual (antes SW Sapiens caía por error al flujo de Facturapi y pedía `FACTURAPI_USER_KEY`).
- Tests: `tests/Unit/CfdiExpressPacTest.php` (Http::fake): payload, idempotencia, merchant por RFC, público en general, errores 402/422, modo por `pac_id`, cancelación.
- **Bug resuelto: CFDI por más de lo cobrado (2026-10-07)**: `buildNormalizedInvoice()` usaba `precio_unitario` de lista, ignorando descuentos de línea y el descuento por puntos — afectaba a todos los PAC. Ahora usa `venta_items.subtotal` (ya con descuento de línea) y reparte el descuento a nivel venta (`venta.total - venta.impuesto` vs suma de partidas) con `App\Support\ProrrateoDescuento::repartir()` (proporcional, residuo de redondeo a la partida mayor). `precio_con_iva = importe / cantidad`. Partidas que quedan en $0 no se incluyen (sin contraprestación); si no queda nada, error "La venta no tiene importe a facturar". No usa `cartDiscount` de CFDI Express para no depender de su semántica. Puede quedar diferencia de centavos porque el PAC recalcula base/IVA por partida.
- **Bug resuelto: canje de puntos restado dos veces (2026-10-07)**: el POS mandaba `total`/`descuento` ya con los puntos aplicados y `VentaController@store` volvía a restarlos → venta y `cajas.total_*` quedaban por debajo de lo cobrado (ej. $100 con 10 pts: se cobraban $90 y se registraban $80). Fix doble: (1) el POS ahora manda `total`/`descuento` SIN puntos y `pagos.monto` con puntos; (2) cuando hay `puntos_canjeados`, el backend ignora `total`/`descuento` del cliente y los recalcula desde las partidas (`subtotal + impuesto - descuentoPuntos`, `descuento = suma de descuentos de línea`). Esto cubre también la app desktop y ventas offline encoladas con el POS anterior. La validación de crédito ahora corre después del canje. Ventas con canje registradas antes de este fix tienen `total` mal (de menos). Test: `tests/Feature/VentaCanjePuntosTest.php`.
- Webhooks de CFDI Express (`invoice.stamped`/`invoice.cancelled`, firma `CFDI-Signature`) quedan para una fase posterior.
- **Validado contra sandbox real (2026-10-07)**: emisor EKU9003173C9 (CSD de prueba del SAT, contraseña del kit `12345678a`) → público en general y receptor XIA190128J61: timbrado ~3s, Total del XML = lo cobrado, `InformacionGlobal` presente en público, reintento con mismo cuerpo devuelve el mismo UUID, PDF descargado, cancelación `cancelled`.
- **Fixes que salieron de esas pruebas**:
  - Público en general: `receiver.zip` debe ser el CP **registrado en el merchant** (lugar de expedición real), no el de la config local — CFDI Express rechaza si difieren. El merchant se cachea como `{id, zip, regimenFiscal, serie}` y `setup()` sincroniza (PATCH) CP/régimen/serie del merchant existente con la config del negocio; el RFC nunca se cambia.
  - CFDI40139: en personas morales (RFC de 12) la razón social va SIN régimen societario. `razonSocialCfdi()` quita `SA DE CV`, `SAPI`, `S DE RL`, `SC`, `AC`, etc. al crear el merchant y al tomar el CN del certificado en `subirCsd()`. Personas físicas no se tocan.
  - Idempotencia: la key `cfdi-{sha1(payload)}` solo se repite si NO hubo respuesta (timeout). Si CFDI Express respondió con error (o `stamp_failed`), se incrementa `cfdi_express_idem_fail_{hash}` (cache 24h) y el siguiente intento usa `cfdi-{hash}-r{n}`; si no, replicaría el error guardado aunque la causa (CSD, PAC) ya se corrigió. 409 (en vuelo) no rota.
  - El CSD de prueba CACX7605101P8 NO timbra en su sandbox: su PAC conserva la serie anterior aunque se reemplace el CSD y responde "no encontrado en lista LCO". Usar EKU9003173C9 para pruebas.
  - Tests: `Http::preventStrayRequests()` en `CfdiExpressPacTest` — un stub faltante mandó una petición real a la API.

## Reset completo de tenants — `php artisan tenants:reset` (2026-10-07)
- Comando `app/Console/Commands/ResetTenants.php`. Sin `--execute` solo simula (lista tablas y filas). Con `--execute` pide escribir `BORRAR TODO` (o `--confirm="BORRAR TODO"` en modo no interactivo).
- Conserva: superadmins (`is_superadmin`), `planes` (con `stripe_price_id`), `permissions`, `superadmin_config`, `stripe_webhook_events`, `migrations` y el instalador en `storage/app/public/desktop`. Vacía TODAS las demás tablas (lista dinámica con `Schema::getTableListing()`), borra usuarios/tokens de tenants, `storage/app/public/{config,productos}` y hace `Cache::flush()`.
- **Bug resuelto (2026-10-07)**: `Schema::getTableListing()` sin argumentos en MySQL lista las tablas de TODAS las bases visibles para el usuario (el servidor de producción hospeda otras apps) y el comando tronó con `eventpos.app_notifications doesn't exist`. Ahora se llama con el schema de la conexión (`getDatabaseName()`, o `main` en SQLite) y `schemaQualified=false`. Nunca listar tablas sin schema en código que borra.
- Usa `DELETE` y no `TRUNCATE` a propósito: no reinicia AUTO_INCREMENT. Hay estado fuera de MySQL amarrado al id de empresa (sesión Baileys `empresa-{id}`, logo `config/{id}`, cache `ventas_configuracion_{id}`); si un id se reutilizara, un tenant nuevo heredaría el WhatsApp/logo/config de uno borrado. Aun así el comando cierra las sesiones Baileys (`logout`) antes de borrar y limpia logos y cache.
- Aborta si no hay superadmin, o si hay empresas con `stripe_subscription_id` (borrar en BD no cancela el cobro en Stripe) salvo `--ignore-stripe`.
- Borrar solo la tabla `empresas` NO sirve: las tablas principales (users, ventas, productos, clientes…) tienen `empresa_id` con `nullOnDelete` y quedarían filas huérfanas.
- Nunca usar `migrate:fresh` en producción: además de borrar todo, `PlanesSeeder` no restaura `stripe_price_id` y el checkout de Stripe se rompe.
- Test: `tests/Feature/ResetTenantsCommandTest.php`.

## SuperAdminSeeder sin contraseña en código (2026-10-07)
- Antes tenía la contraseña del superadmin en texto plano en el repo (está en el historial de git → considerarla comprometida y rotarla). Ahora usa `SUPERADMIN_EMAIL`/`SUPERADMIN_PASSWORD` del `.env`; si no hay password y el usuario no existe, se omite; si el usuario existe, solo cambia la contraseña cuando `SUPERADMIN_PASSWORD` está definida.
- **Bug resuelto: logout de Baileys no borraba la sesión (2026-10-07)**: en `whatsapp-baileys/src/server.js`, `POST /sessions/{key}/logout` hacía `await socket.logout()` antes de `clearStoredSession()`; si el socket ya estaba cerrado, `logout()` lanzaba error, respondía 422 y la carpeta `sessions/empresa-{id}` quedaba huérfana (pasó en el primer `tenants:reset` de producción). Ahora: cancela reconexiones pendientes, intenta `logout()` con timeout de 10s, si falla cierra el socket, y SIEMPRE borra la sesión guardada. `closingSessions` evita que el evento `close` de ese socket programe una reconexión que volvería a crear la carpeta.

## Fondo mínimo de apertura de caja validado en backend (2026-10-07)
- `CajaController@abrir` ahora rechaza (422) `fondo_inicial` menor a `pos.fondo_minimo_apertura` (config por sucursal vía `ConfiguracionController::mergedConfig()`, default 1000). Antes solo lo validaba `AbrirCaja.jsx` y se podía saltar (app desktop vieja, API directa). Un fondo MAYOR al mínimo se permite: la opción es un mínimo, no un monto fijo. Test: `tests/Feature/CajaAperturaMinimoTest.php`.

## Stripe: fin de periodo leído de los items de la suscripción (2026-12-13)
- **Bug resuelto**: `stripe/stripe-php` v20 usa la API `2026-04-22.dahlia`. Desde la API basil (2025-03-31) Stripe quitó `current_period_end` de la raíz de la suscripción y lo movió a `items.data[].current_period_end`. `WebhookController` solo leía la raíz → `null` → `plan_vigente_hasta` nunca se actualizaba al pagar (se quedaba con la fecha de la prueba y el tenant podía quedar vencido aunque pagara).
- Fix: `WebhookController::periodEnd()` lee la raíz (eventos con versión vieja del endpoint) y si no existe toma el mayor `current_period_end` de los items. Se usa en `syncSubscriptionState`, `handleSubscriptionUpdated` y `handleSubscriptionDeleted`. `handlePaymentSucceeded` también lee la suscripción de `invoice.parent.subscription_details.subscription` (ubicación nueva) antes de caer a `empresa.stripe_subscription_id`.
- Al tocar cualquier campo de objetos de Stripe, revisar el changelog de la versión de API que fija `stripe-php` (`vendor/stripe/stripe-php/lib/Util/ApiVersion.php`), no la del dashboard.
- Desarrollo local: Stripe no alcanza `localhost`. Usar `stripe listen --api-key <sk_test> --forward-to http://localhost:8080/api/webhook/stripe` y poner en `.env` el `whsec_` que imprime (`stripe listen --print-secret`); el secreto de un endpoint del dashboard no sirve para el CLI. Para reprocesar un evento ya registrado hay que borrar su fila en `stripe_webhook_events` (si no, se ignora como duplicado) y `stripe events resend <evt>`.
- Test: `tests/Feature/StripeWebhookPeriodEndTest.php` (formato viejo en raíz y nuevo en items, con firma real).

## Mensajes de validación en español (2026-12-13)
- **Bug resuelto**: con `APP_LOCALE=es` no existía `lang/es/`, así que todos los errores de validación salían como la clave cruda (`validation.exists`, `validation.required`…). Agregados `lang/es/validation.php` (todas las reglas de Laravel 13 + `attributes` con nombres legibles: `proveedor_id` → "proveedor", `items.*.producto_id` → "producto", etc.), `auth.php`, `passwords.php` y `pagination.php`.
- `config/app.php`: default `locale=es`, `fallback_locale=en` (y `.env.example` igual). Con fallback `es` una clave faltante vuelve a mostrarse cruda; con `en` cae al texto en inglés que trae el framework. En producción poner `APP_FALLBACK_LOCALE=en`.
- Al agregar un campo nuevo con nombre técnico (`*_id`), darle nombre legible en `attributes` de `lang/es/validation.php`.
- Test: `tests/Unit/TraduccionesValidacionTest.php`.

## Puntos de lealtad como módulo POR EMPRESA (2026-12-13)
- Reemplaza la decisión del 2026-08-17 ("no es módulo"): ahora es el módulo `puntos_lealtad`, que el superadmin prende/apaga por cliente (lista de módulos de la empresa en `Empresas.jsx`, endpoint existente de toggle por módulo).
- **No es módulo de plan**: `Empresa::MODULOS_POR_EMPRESA = ['puntos_lealtad']`. Todas las sincronizaciones con el plan usan `$empresa->modulosDePlan()` (excluye esos módulos) en vez de `modulos()`: renovación/actualización Stripe (`WebhookController::sincronizarModulos`), `BillingController::cambiarPlan`, asignar plan en superadmin, borrar plan (`PlanController::destroy`), `PlanesSeeder` y `billing:audit-production`. Si no, lo que el superadmin apaga se reactivaría en el siguiente cobro. Cualquier código nuevo que resetee módulos por plan debe usar `modulosDePlan()`.
- NO agregarlo a `PlanesSeeder` ni a la lista de módulos de `Planes.jsx` (si un plan lo incluyera, el loop `updateOrCreate` del plan lo forzaría a activo).
- Default activo: está en `RegisterController::MODULOS_TRIAL` y `EmpresaController::modulosDefault()`. Migración `2026_12_13_000001_add_puntos_lealtad_module_to_empresas` lo crea activo para las empresas existentes (mismo comportamiento que antes).
- Gate backend: `LoyaltyService::config()` fuerza `activo=false` si el módulo está apagado (`LoyaltyService::moduloActivo()`), así no se acumulan ni canjean puntos aunque el negocio tenga la casilla de Configuración prendida. Las ventas viejas conservan sus puntos y la cancelación los revierte igual.
- `Empresa::tieneModulo($key)` helper nuevo.
- Test: `tests/Feature/ModuloPuntosLealtadTest.php` (módulo apagado anula la config; una renovación Stripe sincroniza módulos de plan pero no toca `puntos_lealtad`, ni apagado ni prendido).

## Links de correos al frontend: `config('app.frontend_url')` (2026-12-15)
- **Bug resuelto**: el correo de restablecer contraseña mandaba a `http://localhost:5173/reset-password...` en producción. Causa: `ResetPasswordNotification` usaba `config('app.frontend_url', env('FRONTEND_URL', ...))`, pero esa clave no existía en `config/app.php` y con la config cacheada (`php artisan optimize`) `env()` fuera de `config/` devuelve `null` → caía al default localhost. Mismo bug en `emails/welcome.blade.php` (links a dashboard y Mi Plan).
- Fix: `config/app.php` → `'frontend_url' => rtrim(env('FRONTEND_URL', 'http://localhost:5173'), '/')`; notificación y vista usan `config('app.frontend_url')`. Producción necesita `FRONTEND_URL=https://eventpos.online` en `.env` + `php artisan optimize`.
- **Regla**: nunca `env()` en `app/`, `resources/` ni `routes/`; solo dentro de `config/*.php`.
- Test: `tests/Feature/ResetPasswordLinkTest.php`.

## Agregar existencias desde el POS (2026-12-15)
- `POST /api/productos/{producto}/agregar-stock` `{cantidad: int 1..100000}` (`ProductoController::agregarStock`, grupo `can:gestionar productos`). **Suma**, no reemplaza: `lockForUpdate` + `increment` dentro de transacción para que dos cajas no se pisen. Si el producto está ligado a Mercado Libre sincroniza con `syncProductData` (fallo solo se loguea).
- Uso: en el POS, al tocar un producto sin existencias (o "+" cuando la venta ya tiene todo el stock), se abre `AgregarStockModal` (dentro de `POS.jsx`): captura piezas → suma stock → actualiza el stock del producto en todas las ventas abiertas (`cartStore.setItemStock`) → agrega 1 a la venta. Sin permiso `gestionar productos` (cajero) solo muestra aviso "pide a un supervisor".
- No existe tabla de movimientos de inventario: el incremento no deja historial (quién/cuándo). Si se necesita auditoría, agregar ledger tipo `inventario_movimientos`.
- Test: `tests/Feature/AgregarStockTest.php`.

## Reportes por categoría (2026-12-15)
- `GET /api/reportes/{general,ventas-por-dia,productos-top}` aceptan `categoria_id`. El filtro usa la **categoría actual del producto** (`ReportesController::productoIdsCategoria()`, incluye productos borrados): `venta_items` no guarda categoría, así que si el negocio mueve productos a "Rezagados" el reporte incluye también sus ventas anteriores.
- Con categoría: `general` cuenta las ventas que traen algún producto de la categoría y suma **solo sus partidas** (ingresos, costo, por tipo de pago, canceladas), no el total del ticket. El inventario se limita a esos productos. `ventas.unidades` = piezas vendidas (también sin filtro).
- `ventas-por-dia` ahora se calcula por partidas y devuelve `unidades`. Sin filtro, `monto` sigue siendo el total cobrado de los tickets (incluye descuentos a nivel venta). Con filtro, `monto` es la suma de partidas de la categoría (no descuenta canje de puntos ni descuentos globales).
- `productos-top` con categoría devuelve TODOS los productos de la categoría (también sin ventas) con `stock` y `ultima_venta`.
- **Bug resuelto**: `/api/reportes/categorias` agrupaba por `venta_items.categoria_id`, columna que no existe → 500 en cada carga de Reportes. Ahora agrupa por la categoría actual del producto.
- Frontend `Reportes.jsx`: selector de categoría, periodo "Hoy", aviso del filtro activo, gráfica de piezas por día y tabla con stock actual y última venta. Con filtro, las tarjetas de crédito/abonos (que son del cliente, no de la categoría) se cambian por piezas vendidas / piezas en inventario. Subtítulo del periodo se mostraba un día antes (fecha parseada en UTC): ahora usa `T12:00:00`.
- Test: `tests/Feature/ReportesCategoriaTest.php`.

## Kardex de inventario y entradas de mercancía (2026-12-15)
- Tabla `inventario_movimientos` (append-only, modelo `InventarioMovimiento`): `tipo` (`inicial|venta|cancelacion|entrada|ajuste|importacion|mercado_libre`), `cantidad` (+/−), `stock_antes`, `stock_despues`, `costo_unitario`, `referencia` (folio), `nota`, `user_id`, `venta_id`, `entrada_id`.
- **Todo cambio de stock se registra solo**: observer en `Producto::booted()` (`created`/`updated` con `wasChanged(stock)`) llama `InventarioService::registrarCambio()`. Funciona también con `increment()/decrement()` (Laravel dispara `updated` y conserva el original). `stock_despues` se lee de la BD (no del modelo en memoria, que puede estar viejo).
- Cada camino declara su contexto con `InventarioService::con([tipo, referencia, nota, venta_id, entrada_id, costo_unitario], fn)`: `VentaController@store` (venta, folio), `@cancelar` (cancelacion, motivo), `ProductoController@update` (ajuste, acepta `motivo_stock`), `@importar` (importacion), `@agregarStock` (entrada "Punto de venta"), `MercadoLibreService` (webhook de item y órdenes → mercado_libre). Sin contexto: alta = `inicial`, edición = `ajuste`. **Código nuevo que toque stock debe envolverse en `con()`**; si no, queda como ajuste genérico (pero queda).
- La migración `2026_12_15_000001` crea un movimiento `inicial` por cada producto con stock ≠ 0: el historial anterior no existe.
- **Entradas de mercancía** (`entradas_mercancia`, modelo `EntradaMercancia`, folio `E-000001` por empresa): `POST /api/inventario/entradas` `{proveedor_id?, nota?, actualizar_costo?, items:[{producto_id, cantidad, costo_unitario?}]}` → `InventarioService::registrarEntrada()` en una transacción: suma stock de cada producto (repetidos se suman), un movimiento `entrada` por producto, y si `actualizar_costo` actualiza `precio_compra`. Después sincroniza Mercado Libre de los productos ligados.
- Lecturas (`can:ver inventario`): `GET /api/inventario/movimientos` (filtros producto_id, categoria_id, tipo, user_id, fechas, q), `GET /api/inventario/productos/{id}/kardex` (movimientos + resumen entradas/salidas/stock), `GET /api/inventario/entradas`, `GET /api/inventario/entradas/{id}`.
- Permisos nuevos `ver inventario` y `registrar entradas` (migración `2026_12_15_000002` los da a todos los roles `admin`; los demás roles los asigna el dueño en Roles). Registrar entradas y `POST /productos/{id}/agregar-stock` aceptan `registrar entradas` **o** `gestionar productos` (validado en controlador con `canAny`), para poder dar surtido a un empleado sin dejarlo editar productos.
- Tests: `tests/Feature/KardexInventarioTest.php`.

## Admin = acceso total también en backend (2026-12-15)
- **Bug resuelto**: el rol `admin` de cada empresa solo recibía los permisos que existían cuando se registró (`RegisterController` hace `syncPermissions(Permission::all())`). Permisos creados después (`ver dashboard` en algunos tenants, `ver inventario`, `registrar entradas`) no le llegaban: en Roles salía 0/N y, como el frontend deja pasar al admin a todo (Sidebar/RequirePermission), veía el menú pero el backend le respondía 403.
- Fix: `Gate::before` en `AppServiceProvider` → `hasRole(admin)` = true para cualquier `can`/`canAny`/middleware `can:`. Migración `2026_12_15_000003_sync_admin_roles_all_permissions` asigna todos los permisos existentes a cada rol `admin` (solo datos/pantalla). Al crear un permiso nuevo ya no hace falta migración para el admin, pero sí conviene asignarlo en la misma migración para que Roles lo muestre.
- Frontend `Roles.jsx`: el rol `admin` se muestra con todos los permisos activos y bloqueados ("El administrador siempre tiene acceso total").
- Test: `KardexInventarioTest::test_admin_tiene_acceso_aunque_su_rol_no_tenga_el_permiso`.

## Plan personalizado: timbres solo por soporte (2026-12-15)
- `BillingController::comprarTimbres()` responde 422 ("Tu plan es personalizado. Contacta a soporte para recargar timbres.") si `empresa.plan.tipo === 'manual'`. Esos negocios piden timbres al dueño de EventPOS y se recargan desde superadmin (historial de recargas de plan manual).
- `MiPlan.jsx`: con plan manual, el cuadro "Timbres adicionales" sigue mostrando el saldo extra pero sin selector ni botón Comprar; muestra el correo de soporte. "Cambiar plan" y "Gestionar suscripción" ya estaban ocultos para planes manuales.
- Test: `tests/Feature/TimbresPlanManualTest.php`.

## Auditoría de rendimiento y zona horaria (2026-12-16)
- **Bug resuelto: días en UTC**. `app.timezone` es UTC y los filtros usaban `whereDate('created_at', $fecha)` → una venta de las 7 pm (01:00 UTC del día siguiente) caía en el **corte del día siguiente**, y después de las 6 pm "hoy" ya era mañana. Mismo error en Ventas, Reportes (incluye agrupación por día), Inventario, Pagos a proveedores y la fecha de cotizaciones/pedidos públicos.
  - Fix: `App\Support\Fechas` (`hoy()`, `inicioDia()`, `finDia()`, `rangoDia()`, `inicioMes()`, `haceDias()`, `sqlDia()` para GROUP BY) con `config('app.business_timezone')` (`APP_BUSINESS_TIMEZONE`, default `America/Mexico_City`). **No usar `whereDate()` ni `now()->toDateString()` para días del negocio**: además de dar el día UTC, `whereDate()` envuelve la columna en `DATE()` y MySQL no usa índices.
  - Ventas registradas antes del fix no cambian (se guardaban bien en UTC); solo cambia en qué día se muestran.
- Índices nuevos (`2026_12_16_000001`): `ventas(sucursal_id, created_at)`, `ventas(empresa_id, created_at)`, `cajas(sucursal_id, estado)`, `cajas(sucursal_id, abierta_at)`, `abonos(empresa_id, created_at)`.
- **Token Sanctum**: actualizaba `last_used_at` en cada petición (1 escritura por clic). `App\Models\PersonalAccessToken` (registrado con `Sanctum::usePersonalAccessTokenModel`) solo lo guarda si pasaron 5 min.
- **WhatsApp status** (el POS lo consulta cada 15 s por cajero): la respuesta de Baileys se cachea 5 s por `session_key` y solo se escribe en BD (`whatsapp_configs` + `configuraciones`) si algo cambió. Antes reescribía ambas en cada consulta.
- Tests: `tests/Feature/FechasNegocioTest.php`.
- Frontend: pantallas con `React.lazy` (paquete inicial 2.6 MB → 830 KB; gzip 688 → 235 KB). Login, Dashboard, POS y Caja siguen en el paquete inicial (uso offline); el service worker precachea todos los `.js`. `vite:preloadError` en `main.jsx` recarga una vez si después de un deploy falta un archivo viejo.

## Fiscor como PAC de las facturas de EventPOS (2026-12-16)
- Fiscor (repo `../fiscalone`, `https://fiscor.com.mx`) es el sistema de facturación del dueño. Se integra igual que ZAPPIO (`nexora/apps/api/app/Billing/Fiscal/FiscalOneClient.php`): API privada `/api/v1`, contrato 1.1, copia del OpenAPI en `tests/Fixtures/fiscor/fiscalone-internal-v1.json`.
- **Fase 1 (hecha): solo facturas de EventPOS** (suscripciones Stripe, recargas de timbres, manuales de superadmin) con `fiscal_pac_provider = fiscor`. Los negocios NO pueden elegirlo todavía: `PacManager::PROVIDERS` (tenants) no incluye `fiscor`; `PacManager::ADMIN_PROVIDERS` sí y es lo que valida `ConfigFiscalController::update()`. Fase 2 (tenants) requiere API 1.2 en Fiscor: cancelación, público en general/factura global, personas morales, clave SAT por concepto, PPD, y tokens por empresa cifrados.
- `app/Services/Pac/FiscorPac.php` implementa `PacContract`. Tokens en `.env`: `FISCOR_URL`, `FISCOR_TEST_TOKEN`, `FISCOR_LIVE_TOKEN` (`fo_{test|live}_{12hex}_{secreto}`, se crean en Fiscor con `php artisan fiscalone:integration:create`). El ambiente lo elige superadmin (`fiscal_ambiente`, nuevo campo `ambiente` en `POST /api/superadmin/config-fiscal`); un token cuyo prefijo no coincide con el ambiente se considera no configurado.
- La IP del servidor debe estar en la allowlist de la integración (Fiscor contesta 404 genérico si no). Peticiones forzadas a IPv4 (`force_ip_resolve`), sin `Origin`.
- El emisor, CSD, serie, clave SAT, unidad, objeto de impuesto, IVA y formas de pago permitidas viven en la integración de Fiscor, no en EventPOS. Formas de pago que usa EventPOS: `28` (suscripción) y `03` (manual/recarga) → deben estar en `allowed_payment_forms`.
- Emisión: `POST /invoices` con `pricing_mode=total_with_tax`, cada concepto `quantity "1"` y `total` = lo cobrado con IVA, `send_email=false` (EventPOS manda su propio correo). `external_reference` = id del pago (`in_…` de Stripe, `recarga-{id}`, `manual-{empresa}-{ulid}`); Fiscor nunca emite dos CFDI para la misma referencia. `Idempotency-Key` = UUID derivado de `sha1(body)` → un reintento tras timeout es idéntico.
- Fiscor timbra en segundo plano: `crearFactura()` espera hasta ~25 s (polling 2/2/4/8/8 s). Si no terminó, la `SuscripcionFactura` queda `cfdi_status='en_proceso'` y el comando `fiscor:sync` (cada minuto, `routes/console.php`) guarda UUID/XML cuando queda `stamped` y manda el correo; si queda `failed` pasa a `error`. `needs_review` con UUID (TOTALS_MISMATCH) cuenta como timbrado; sin UUID (RECONCILIATION_REQUIRED) sigue en proceso — nunca re-emitir.
- Mientras está `en_proceso`: descargas responden 409, reenviar 422, `solicitar` no crea otra, `GET /billing/invoices/{id}/factura` ignora filas `error` (para poder reintentar).
- `pac_id` = `"{ambiente}:{emission_id}"`: descargas usan el token del ambiente con el que se emitió.
- Limitaciones API 1.1 (lanzan mensaje claro en español): público en general / RFC genérico, personas morales (RFC de 12), PPD, cancelación, subir CSD. Esos casos se hacen a mano en Fiscor.
- `GET /api/superadmin/config-fiscal/fiscor` → tokens presentes por ambiente + `GET /me` (emisor enmascarado, cuenta, créditos). Nunca expone el token.
- Tests: `tests/Feature/FiscorPacTest.php` (`Http::preventStrayRequests`, valida el cuerpo contra el contrato OpenAPI). Al actualizar la API de Fiscor, copiar de nuevo `fiscalone/docs/api/fiscalone-internal-v1.json` a `tests/Fixtures/fiscor/` y correr los tests.
- **Correo de facturas Fiscor en cola (2026-12-16)**: Fiscor genera XML/PDF unos segundos después del timbre (`409 DOCUMENT_NOT_READY`). Antes el controlador esperaba el PDF dentro de la petición: el modal se quedaba ~30 s en "Generando..." y si el PDF tardaba más el correo no salía (solo `Log::error`) aunque la respuesta dijera "enviado", y `cfdi_xml` quedaba vacío. Ahora toda factura con `cfdi_pac=fiscor` (manual, recarga, suscripción, reenvío y `fiscor:sync`) despacha `App\Jobs\EnviarFacturaFiscor` (8 intentos, backoff 20 s → 20 min): guarda el XML si falta y manda el correo con XML+PDF. Requiere el worker de cola corriendo.
- Probado contra Fiscor local (2026-12-16): integración `eventpos` amarrada a la cuenta conectada **EventPos** (serie `EV`) → factura manual $116 a LIPC980601PC6 timbrada como EV-1 en ~4 s, correo con XML y PDF. La cuenta conectada se fija al crear la integración (`--workspace=<id>`); para cambiarla hay que crear otra y revocar la anterior.
- Tests que filtran "hoy" deben usar `Fechas::hoy()`, no `now()->toDateString()`: después de las 6 pm (hora MX) la fecha UTC ya es mañana y el test falla (pasó con `ReportesCategoriaTest`).
- **Conectar Fiscor pegando la API key (2026-12-16)**: ya no hace falta tocar el `.env` del servidor. `POST /api/superadmin/config-fiscal/fiscor/conectar {api_key}` (`throttle:10,1`) valida el formato, prueba la key con `GET /me` **antes** de guardarla y, si Fiscor la acepta, la guarda cifrada (`Crypt::encryptString`) en `superadmin_config.fiscor_{test|live}_token`, deja `fiscal_pac_provider=fiscor` y `fiscal_ambiente` = el del prefijo de la key. `DELETE /api/superadmin/config-fiscal/fiscor/{ambiente}` la olvida. `FiscorPac::token()` usa: key en prueba → guardada en panel → `FISCOR_{AMBIENTE}_TOKEN` del `.env` (respaldo). `GET .../fiscor` devuelve `origen: {test, live}` = `panel|env|null`. Si cambia `APP_KEY` la key guardada ya no se puede descifrar (se loguea `fiscor.token_ilegible`) y hay que volver a pegarla.

## Fiscor para negocios (tenants) — fase 2, base (2026-12-16)
- Decisión del dueño: **modelo A**. Cada negocio usa SU propia cuenta de Fiscor y paga ahí sus timbres; EventPOS no revende timbres de Fiscor. El negocio conecta su cuenta él mismo pegando su API key; el superadmin solo elige `pac_provider = fiscor` en el detalle de la empresa.
- `PacManager::PROVIDERS` ya incluye `fiscor` (y `ADMIN_PROVIDERS = PROVIDERS`). `PacManager::make($provider, ?Empresa $empresa)`: con empresa, `FiscorPac` usa la key del negocio. **Para descargar/cancelar/reenviar el CFDI de una venta pasar siempre `$venta->empresa`**; sin empresa sería el Fiscor de EventPOS.
- `empresas.fiscor_token` (migración `2026_12_16_000002`), cast `encrypted`, en `$hidden`, fuera de `$fillable` (se escribe con `forceFill`). El ambiente sale del prefijo de la key (`FiscorPac::ambienteEmpresa()`); un negocio tiene una sola key. Un negocio **nunca** cae a la key de EventPOS ni al `.env`.
- Endpoints (`can:gestionar facturacion`): `GET /api/facturacion/fiscor` (`activo`, `conectado`, `ambiente`, `conexion{emisor,cuenta,creditos}`, `error`), `POST /api/facturacion/fiscor {api_key}` (prueba con `/me` antes de guardar; 422 si la empresa no tiene Fiscor asignado; `throttle:10,1`), `DELETE /api/facturacion/fiscor`.
- `FacturacionController@facturar` con Fiscor: no exige CSD en EventPOS (exige key conectada) y **no cobra timbre** (ni cuota del plan, ni `timbres_extra`, ni crédito, ni registra `timbres_consumo`).
- **Ventas con Fiscor — API 1.2 (2026-12-16)**: ya se facturan ventas (se quitó el bloqueo). `FiscorPac::crearFacturaVenta()`:
  - Antes de emitir llama `GET /me` (cacheado 10 min, `capacidades()`): exige `contract == "1.2"` y respeta `capabilities` (público en general, personas morales, extranjeros). Si la key no lo permite, error claro sin llamar a `/invoices`.
  - Partidas: `quantity` real (decimales), `total` = importe cobrado con IVA (`buildNormalizedInvoice` ahora agrega `importe` por partida), `vat_rate` de `pos.impuesto`, `sku` = código de barras. `product_code`/`unit_code` solo si el producto tiene clave propia (≠ `01010101` / ≠ `H87`); si no, Fiscor usa las de la key del negocio. Hoy `clave_sat`/`clave_unidad_sat` no se editan desde la UI de productos (pendiente).
  - Público en general: `receiver: {public: true}` sin `global` (Fiscor elige periodo; RESICO mensual). Personas morales: Fiscor quita el régimen de capital y aplica retenciones; la respuesta de `facturar` trae `cfdi_total`/`cfdi_retenido`.
  - `external_reference = "venta-{id}"` (estable). Forma de pago real (`formaPagoFiscor()`: efectivo 01, tarjeta 04, mixto = método de mayor monto en `pagos`); crédito (99/PPD) se rechaza con mensaje.
  - Correcciones: si la referencia ya existe (`409 DUPLICATE_REFERENCE`, o respuesta repetida `Idempotent-Replayed` de una emisión `failed` con `correctable`) se usa `POST /invoices/{id}/retry` con el receptor actual. **Nunca** otro POST ni cambiar la referencia.
  - Correo: lo manda Fiscor al timbrar (`email` + `send_email: true`); EventPOS no manda el suyo en la emisión. "Reenviar por correo" sigue usando el correo de EventPOS (baja el PDF de Fiscor).
  - Si no termina en ~25 s, la venta queda `cfdi_status='en_proceso'` (sin UUID); `facturar` responde 422 si se intenta otra vez. `fiscor:sync` la completa (UUID + XML) o la pasa a `error` (se puede volver a facturar → `/retry`).
  - Cancelación: `POST /invoices/{id}/cancel` (llave derivada del cuerpo). 200 → `cancelado`; 202 o `CANCEL_IN_PROGRESS` → `cancellation_requested`; `ALREADY_CANCELLED` → `cancelado`; `CANCEL_REJECTED/FAILED` → error "sigue vigente". `fiscor:sync` revisa cada 15 min las `cancellation_requested` (`invoice.status`: `cancelled` → `cancelado`, `active` → `timbrado`). Aplica también a las facturas de EventPOS. El webhook `invoice.cancelled` no se usa (se concilia por polling).
  - `GET /api/facturacion/fiscor` agrega `contrato`, `conexion.serie` y `puede{facturar_ventas, publico_general, personas_morales, extranjeros, cancelar, retenciones, formas_pago}` para la UI.
  - `INSUFFICIENT_CREDITS` de un negocio no dispara `Log::critical` (el saldo es suyo, no de EventPOS).
  - **Bug resuelto: no salía "Generar CFDI" con Fiscor (2026-12-16)**: POS y Ventas exigían `facturacion.csd_subido`, que con Fiscor nunca se marca (el CSD vive en Fiscor). `ConfiguracionController::attachFacturacionEstado()` agrega a la respuesta `facturacion.pac` y `facturacion.lista` (calculados, `update()` los descarta): con Fiscor `lista` = API key conectada; con otros PAC = `csd_subido`. El frontend usa `activa && (lista ?? csd_subido)`.
  - **Bug resuelto: cancelar una venta no cancelaba su CFDI (2026-12-16, todos los PAC)**: `VentaController@cancelar` ahora, si la venta tiene CFDI vigente, primero llama `FacturacionController::cancelarCfdiDeVenta($venta, '03')` (motivo 03: la operación no se llevó a cabo; mismo método que usa `POST /ventas/{id}/cfdi/cancelar`). Si el PAC/SAT rechaza, responde 422 y la venta NO se cancela. Si queda `cancel_pending`, la venta se cancela y el CFDI queda `cancellation_requested` (lo concilia `fiscor:sync`). Ventas canceladas antes del fix pueden tener CFDI vigente: el detalle permite cancelarlo.
- **Cancelar facturas de EventPOS y aviso de duplicado (2026-12-16)**: `POST /api/superadmin/facturas/{factura}/cancelar {motivo, uuid_relacionado?}` (`SuscripcionFacturaController::cancelarSuperAdmin`) cancela con el PAC que la emitió; 200 → `cancelado`, pendiente → `cancellation_requested` (`fiscor:sync` la concilia cada 15 min). Antes no existía forma de cancelar desde superadmin. `facturarManual` sigue permitiendo varias facturas por empresa (cada una es un pago), pero si hay una igual (mismo RFC sin importar mayúsculas + mismo monto, no cancelada) en las últimas 24 h responde `409 {code: 'posible_duplicado'}` salvo `confirmar_duplicado: true`.
- Tests: `tests/Feature/FiscorTenantTest.php` (cuerpo 1.2 validado contra el OpenAPI, público, capacidades, crédito, contrato 1.1, `/retry`, sync de en proceso y cancelación). Fixture actualizado al contrato 1.2.

## Surtir desde la foto del ticket del proveedor (2026-12-17)
- Inventario → pestaña **Desde ticket**. Se suben 1–4 fotos del mismo ticket. La IA lee los renglones `{codigo, descripcion, cantidad, precio_unitario, importe}`; el usuario revisa cada renglón y al guardar se registra UNA entrada de mercancía (mismo kardex/folio `E-…` que Surtir).
- IA: Google Gemini (capa gratis). `GEMINI_API_KEY`, `GEMINI_MODEL` (default `gemini-flash-lite-latest`), `GEMINI_THINKING` (default `minimal`), `GEMINI_TIMEOUT` (default 50 s, debajo del timeout de 60 s de nginx; sin reintentos de conexión por la misma razón).
- **Por qué Flash-Lite + thinking minimal**: con el ticket real de 33 renglones, `gemini-flash-latest` (Gemini 3.x, piensa por default) tardó >50 s y pasaba el timeout; con `thinkingLevel=low` 48 s. Flash-Lite + `minimal` tardó ~5 s con el mismo resultado (total $6,080.80 y 166 piezas exactos). Flash no acepta `minimal`: si el modelo rechaza el nivel (400 con "thinking"), se reintenta una vez sin `thinkingConfig`. 503 (saturado) → mensaje "intenta en un minuto". Contrato `App\Services\TicketIa\LectorTicket`; implementación `GeminiLectorTicket` (header `x-goog-api-key`, nunca la key en la URL; `responseSchema` JSON, `temperature 0`). Se elige con `TICKET_IA_PROVIDER` (binding en `AppServiceProvider::register`); para cambiar de IA solo se agrega otra implementación. Errores → `TicketIaException` con mensaje en español (429 límite, key inválida, sin JSON).
- Endpoints (`registrar entradas` o `gestionar productos`, validado en controlador):
  - `POST /api/inventario/ticket/leer` (multipart `fotos[]` jpg/png/webp/heic ≤10 MB, `proveedor_id?`), `throttle:ticket-ia` (6/min y 60/día por empresa). Responde `lineas[]` con `metodo` (`codigo`|`aprendido`|`nombre`|null), `producto`, `sugerencias` (top 3) y `revisar` (cantidad × precio ≠ importe o decimales), más `cuadre` (total y artículos del ticket vs suma leída).
  - `POST /api/inventario/ticket/confirmar` `{proveedor_id?, nota?, actualizar_costo?, categoria_id?, lineas:[{producto_id | nuevo:{nombre, precio, codigo_barras?, categoria_id?}, cantidad, costo_unitario?, codigo_ticket?, descripcion_ticket?}]}`. Crear productos nuevos exige `gestionar productos` (403 si no). Todo en una transacción: crea nuevos con stock 0 → aprende códigos → `InventarioService::registrarEntrada()`.
- Emparejado (`TicketCompraService::emparejar`), en orden: (1) código exacto contra `codigo_barras`/`codigo`, comparando sin ceros a la izquierda (UPC-12 del ticket = EAN-13 guardado con 0); (2) código aprendido en `producto_codigos_proveedor` (primero el del mismo proveedor); (3) nombre parecido (sin acentos, tokens + `similar_text`) → solo sugerencia, el usuario debe confirmar. Sin match → producto nuevo con nombre/código/costo prellenados.
- Tabla `producto_codigos_proveedor` (`empresa_id`, `proveedor_id` 0 = sin proveedor, `clave` = código normalizado o `d:` + descripción normalizada, `producto_id`), unique `(empresa_id, proveedor_id, clave)`. Se llena al confirmar: el siguiente ticket del proveedor sale emparejado solo.
- **Costo**: se guarda el precio unitario tal como viene impreso en el ticket (decisión del dueño), sin quitar IVA.
- El frontend reduce las fotos a ~2000 px JPEG antes de subir (las del celular pesan 3–5 MB) y guarda la revisión en `localStorage` (`ticket-borrador-{empresa}-{sucursal}`) para no gastar otra lectura si se cierra la pantalla.
- Test: `tests/Feature/TicketCompraTest.php` (`Http::preventStrayRequests`).
- **Proveedor, categoría y margen por producto nuevo (2026-12-17)**: `nuevo.proveedor_id` y `nuevo.categoria_id` son opcionales por renglón; si la llave viene (aunque sea `null` = "sin …") manda el renglón, si no viene se usa el general (`proveedor_id`/`categoria_id` del cuerpo). La entrada y los códigos aprendidos siempre usan el proveedor general (el del ticket). El precio de venta lo calcula el frontend con la misma fórmula de margen que el alta de productos.
- **Precio de venta de productos existentes (2026-12-17)**: `lineas.*.precio_venta` (opcional, solo con `producto_id`) actualiza `productos.precio` en la misma transacción; requiere `gestionar productos` (403 si no). Sin `precio_venta` el precio no se toca. Caso de uso: el proveedor subió el costo y se ajusta el precio al surtir.

## Marcas de producto (2026-12-18)
- Catálogo `marcas` igual a `categorias` (modelo `Marca`, scope por tenant, `MarcaController` CRUD en `/api/marcas`, permisos `ver marcas`/`gestionar marcas`). `productos.marca_id` nullable con `nullOnDelete`: borrar una marca deja sus productos sin marca.
- La migración `2026_12_18_000001_create_marcas_table` crea los permisos y los da a los roles `admin` y a los roles que ya tenían `ver/gestionar categorias`.
- **No es módulo de plan**: es submódulo de `categorias` (`Empresa::SUBMODULOS`). No agregarlo a `PlanesSeeder`, `modulosDefault()` ni `MODULOS_TRIAL`.
- Producto acepta `marca_id` o `marca` (nombre → se busca o se crea). Importar Excel: columna `marca`; si el archivo no la trae no se borra la marca existente. Ticket con IA: Gemini lee la marca, `emparejar` devuelve `marca {id|null, nombre}` y `confirmar` acepta `nuevo.marca_id`/`nuevo.marca`. Importar desde ML toma el atributo `BRAND`; publicar en ML usa la marca del producto si no se manda `BRAND`.
- Filtros `marca_id` en `GET /productos` (también `marca` por nombre y búsqueda `q`), kardex (`/inventario/movimientos`, que también acepta `categoria_id`) y reportes (`general`, `ventas-por-dia`, `productos-top`; se combinan con `categoria_id`). `GET /api/reportes/marcas` agrupa ventas por marca.
- Test: `tests/Feature/MarcasTest.php`.

## Regla: atributos nuevos de producto en TODOS lados (OBLIGATORIA)
- Al agregar un campo o atributo nuevo de producto (como marca, categoría o proveedor), implementarlo en **todos** los puntos de `docs/PRODUCTO_CAMPOS.md`, en backend y frontend: modelo, formulario completo, alta rápida, importación Excel, ticket con IA, Mercado Libre, listado (columna, filtro, exportar), kardex, reportes, permisos/Roles y tests.
- Si un punto no aplica, anotarlo en esa lista con el motivo. Actualizar `docs/PRODUCTO_CAMPOS.md` en la misma tarea.

## Campos personalizados de producto (2026-12-18)
- Cada negocio define sus campos extra (Talla, Color, Material…): tabla `campos_producto` (`empresa_id`, `nombre` único por empresa, `tipo` texto|numero|lista, `opciones`, `mostrar_en_tabla`, `orden`), modelo `CampoProducto` con scope por empresa. Valores en `productos.atributos` (JSON `{id: valor}`, cast `array`).
- `GET /api/campos-producto` (`ver productos`), `POST/PUT/DELETE /api/campos-producto/{campo}` (`gestionar productos`). Borrar un campo quita su valor de todos los productos.
- Producto acepta `atributos` (objeto, o JSON en texto cuando llega por FormData con fotos). `ProductoController::normalizarAtributos()`: ignora ids de otros negocios, número → float, lista → si el valor no existe se agrega a `opciones`, vacío = quitar. El formulario reemplaza; la importación (`productos.*.atributos`) combina con lo que ya tenía el producto.
- Filtro `campo_id` + `campo_valor` en `GET /productos` (exacto en número/lista, "contiene" sin mayúsculas en texto) y `q` busca también en los valores. En MySQL el JSON compara distinguiendo mayúsculas: por eso `LOWER(CAST(atributos AS CHAR))`.
- Regla: si un dato solo sirve a algunos negocios, usar campo personalizado; columna nueva solo si EventPOS necesita el dato para su lógica. Ver `docs/PRODUCTO_CAMPOS.md` sección 7.
- Test: `tests/Feature/CamposProductoTest.php`.

## Ticket: categoría y marca de productos existentes (2026-12-18)
- `POST /api/inventario/ticket/confirmar` acepta `lineas.*.categoria_id` / `lineas.*.marca_id` en renglones con `producto_id`: llave presente = cambiar (null = quitar), ausente = no tocar. Requiere `gestionar productos` (403). `emparejar` devuelve `categoria_id`/`marca_id` en `producto`.

- **Reportes: conteos de inventario (2026-12-18)**: en `GET /api/reportes/general`, `bajo_stock` ya no incluye los agotados (van solo en `sin_stock`; antes el mismo producto salía en los dos). El bloque de inventario siempre es la existencia ACTUAL, no la del periodo. En `Reportes.jsx` las unidades en existencia salen solo en la tarjeta de inventario (antes en las cuatro) y la dona usa el color de cada método de pago.

- **Stock mínimo general por negocio (2026-12-18)**: `config.inventario.stock_minimo` (sección de EMPRESA, no de sucursal; Configuración → Inventario; default 1, rango 1–9999). Aplica a productos sin mínimo propio (null/0, como los importados). Bajo = `0 < stock < mínimo` (tener justo el mínimo está bien; con 1 solo se avisa al agotarse); agotado va aparte; a surtir = lo que falta para el mínimo. Antes: 5 fijo en frontend y 0 en Reportes. Frontend: `src/utils/stock.js` (`minimoGeneral(config)`, `stockMinimo`, `esStockBajo`, `piezasPorPedir`); backend: `InventarioService::stockMinimoGeneral()`, `Producto::esStockBajo()`. No escribir el número a mano en una pantalla; si cambia la regla, cambiarla en los dos.
- **Bug resuelto: filtros de Productos solo veían la página actual (2026-12-18)**: "Stock bajo", "Sin stock" y los de Mercado Libre se filtraban en el frontend sobre los 50 de la página (tabla vacía con paginación de 256). Ahora `GET /api/productos` acepta `stock=bajo|sin_stock` y `mercado_libre=published|not_published`. El listado ordena además por `id` (los importados comparten `created_at`). Exportar selección consulta al servidor, porque la selección abarca varias páginas. **Regla**: en listas paginadas, todo filtro va en el servidor.

## Varios proveedores por producto (2026-12-19)
- Tabla `producto_proveedor` (`producto_id`, `proveedor_id`, `ultimo_costo`): TODOS los proveedores del producto, incluido el principal. `productos.proveedor_id` dice cuál es el principal. La migración `2026_12_19_000001` liga el proveedor que ya tenía cada producto, con su precio de compra como último costo. El stock es uno solo, sin separar por proveedor.
- API: las respuestas de productos traen `proveedores[]` con `pivot.ultimo_costo`. Guardar: `proveedor_id` (principal) + `proveedores: [{id, costo}]` (reemplaza la lista; JSON en texto si va en FormData). Si un cliente anterior (desktop) solo manda `proveedor_id`, reemplaza al único que había; con varios, conserva los demás. Proveedores de otro negocio → 422.
- El modelo `Producto` mantiene la liga del principal en `created`/`updated` (`reflejarProveedorPrincipal`), venga de donde venga el cambio. Con un solo proveedor, su costo ES `precio_compra`. Para agregar uno usar `ligarProveedor()`; para reemplazar la lista, `guardarProveedores()`. No escribir la tabla a mano.
- Surtir y ticket con foto: comprarle a un proveedor lo agrega al producto y actualiza su último costo; queda como principal solo si no tenía. En un producto nuevo del ticket, si el renglón eligió otro proveedor, el del ticket no se agrega (`ligar_proveedor`). Sin costo capturado se usa el último de ese proveedor (en Surtir sale como sugerencia).
- Filtro `proveedor_id` de productos: cualquiera de sus proveedores. No se puede borrar un proveedor que surte algún producto, aunque sea adicional. **Cortes agrupa solo por el principal** (contar todos duplicaría la venta).
- Frontend: `ProveedoresProducto.jsx` (formulario), `utils/proveedores.js` (`costoDeProveedor`, `otrosProveedores`, `proveedorMasBarato`). En la tabla de Productos sale el principal y `+N`. Excel: columnas "Otros proveedores" (separados por `;`, se reimporta) y "Más barato con", solo si algún producto tiene más de uno; "Total compra" sigue usando P. Compra.
- Importar Excel solo AGREGA proveedores (`otros_proveedores`); quitar se hace en el formulario.
- **Bug resuelto al importar**: un archivo sin categoría/proveedor borraba los del producto existente; ahora se conservan. Además el encabezado "Categoría" (con acento, el del propio Excel exportado) no se reconocía. `buildAutoMapping` busca primero coincidencia exacta.
- Test: `tests/Feature/ProveedoresMultiplesTest.php`.

## Importar Excel sin duplicar, vista previa y Revertir (2026-12-19)
- Toda la lógica está en `App\Services\ImportacionProductosService` (antes en `ProductoController::importar`). Tablas `importaciones_productos` (una carga) e `importacion_producto_items` (por producto: `antes`, `despues`, `stock_delta`, `movimiento_id`). Solo se pueden revertir cargas hechas desde esta versión.
- **Emparejar**: solo en la sucursal donde se importa (antes se buscaba en todo el negocio y el producto se MOVÍA de sucursal). Por código de barras, ignorando ceros a la izquierda (Excel los quita; el código guardado no se pisa). Sin código, por nombre exacto (sin distinguir mayúsculas ni espacios de más). Código nuevo + producto del mismo nombre sin código → se le pone el código. Varios iguales → error del renglón, nunca adivinar. Producto repetido en el archivo → solo cuenta el primer renglón.
- **Lo que no viene en el archivo no se toca** (antes precio, costo y stock quedaban en 0). Un renglón inválido es un error de ese renglón, no tumba la carga.
- Endpoints (`gestionar productos`): `POST /productos/importar/previa` (no guarda nada), `POST /productos/importar` (`productos[]` con `fila`, `archivo?`, `importacion_id?`: los archivos grandes van en partes de 500 con el mismo id), `GET /importaciones-productos`, `GET /importaciones-productos/{id}` (qué pasaría al revertir), `POST /importaciones-productos/{id}/revertir` (todo o nada, una sola vez).
- **Revertir**: `plan()` decide por producto y `revertir()` lo ejecuta; el aviso y el resultado salen del mismo cálculo. Creados → se eliminan (soft delete), salvo que tengan ventas, cotizaciones, pedidos, publicación de ML, otros movimientos, foto o ediciones. Actualizados → vuelve cada campo que nadie cambió después. Stock → se resta lo que sumó la carga (10→50, venden 3 → queda 7), salvo conteo a mano o sincronización de ML posterior. También borra las categorías, marcas y proveedores que creó la carga y nadie usa. No borra los campos personalizados creados.
- Dos cargas sobre el mismo producto: al revertir la vieja no se toca el producto, pero la nueva hereda su `antes` (`heredar()`), así revertir en cualquier orden regresa al estado original.
- Los ids se leen FUERA de la transacción y luego se bloquean los productos: en MySQL la primera lectura normal fija la foto de la transacción y se leería un stock viejo.
- Campo nuevo de producto que se importe o cambie: agregarlo en `REGLAS` y en `CAMPOS` del servicio; si no, no se revierte.
- Frontend: `ImportarExcelModal.jsx` (subir → columnas → vista previa → resultado con Revertir), `VistaPreviaImportacion.jsx`, `ImportacionesPanel.jsx` (historial), `utils/importacion.js`.
- Test: `tests/Feature/ImportacionProductosTest.php`.

## Ventas de días anteriores desde el POS (2026-12-20)
- Caso: el negocio vendió varios días con libreta y pasa esas ventas al sistema con su fecha real, sin abrir caja. Solo rol `admin`.
- `POST /api/ventas` acepta `fecha_venta` (`Y-m-d`, anterior a hoy en la zona del negocio y máximo 1 año atrás) y `descontar_stock` (default true). Con `fecha_venta`: `caja_id = null`, no suma a ninguna caja, `created_at` = ese día a mediodía del negocio (cae en su día en ventas, reportes y cortes). Sin `fecha_venta` todo sigue igual (exige caja abierta).
- Columnas nuevas en `ventas`: `capturada_at` (cuándo se pasó al sistema; null = venta normal) y `stock_descontado` (al cancelar solo se regresa stock si se descontó). Con `descontar_stock=false` no se valida ni mueve stock ni se sincroniza Mercado Libre. El kardex conserva la fecha en que se capturó, con nota "Venta del dd/mm/aaaa capturada después".
- La hora no se conoce: donde se muestre `created_at` de una venta, si hay `capturada_at` mostrar solo la fecha (ticket Blade, `escpos.js`, `Ventas.jsx`).
- Frontend: botón "Día anterior" en la barra del POS → `DiaVentaModal.jsx`; el día y `descontarStock` viven en cada venta del carrito (`cartStore`: `fechaVenta`, `setFechaVenta`, `setPrecioItem`, `sinLimiteStock`). Franja ámbar con el día, número de ventas y total registrados (`GET /cortes/hoy?fecha=`). Precio editable por renglón solo en este modo; al volver a hoy se restaura el de lista (`precioLista`). Tras registrar no pide ticket y conserva el día para la siguiente. No funciona sin conexión.
- Test: `tests/Feature/VentaDiaAnteriorTest.php`.

## Ventas: filtro por día (2026-12-20)
- `Ventas.jsx` abre siempre con las ventas de HOY. `FiltroFechas`: Hoy, Ayer, Un día (abre el calendario, con flechas para moverse), Rango y Todas. `dia: null` significa hoy y se calcula en cada render (pantalla abierta al pasar la medianoche). Si no hay resultados ofrece buscar en todas las fechas (un folio viejo no sale en "Hoy").
- `GET /api/ventas` agrega `resumen: {ventas, monto}`: totales de TODO el filtro, sin canceladas. **Bug resuelto**: las tarjetas sumaban solo la página recibida (máximo 50) e incluían las canceladas. La lista ahora tiene paginación.

## Exportar Excel: piezas a pedir y categoría (2026-12-20)
- Las tres exportaciones de Productos (todo, stock bajo, elegir) abren antes `ExportarExcelModal`: categoría, piezas a pedir por producto (default: lo que falta para el mínimo), "mismas piezas para todos los de la lista", total en vivo y "Solo los que voy a pedir".
- `crearExcelInventario(..., { piezas: {id: n} })`: "A reabastecer" usa esas piezas; "Total compra" = piezas × P. Compra (fórmula). Con más de una categoría se agrega la hoja "Por categoría" (SUMIFS ligados a la hoja principal). Las piezas no se guardan: son solo para ese archivo y no cambian el stock.
- **Bug resuelto**: un producto sin categoría se exportaba con el texto "Sin categoría" y al reimportar se creaba esa categoría; ahora la celda va vacía.

## Varias cajas: principal y las que cree el negocio (2026-12-20, cambiado 2026-12-22)
- **Desde 2026-12-22 no hay interruptor ni "chica/grande"**: la caja principal (con la que se vende, tabla `cajas` = turnos) siempre existe y solo se renombra (`sucursales.nombre_caja_ventas`, null = "Caja principal"). El admin crea las demás (`fondos_caja`) con el nombre que quiera. `movimientos_caja` = dinero entre ellas (`inicial`, `entrada`, `gasto`, `traspaso`, `conteo`; origen null = entra de fuera, destino null = gasto). `sucursales.usa_fondos` ya no se usa; `activo` en `GET /caja/fondos` = hay al menos una caja además de la principal.
- **Eliminar** (`DELETE /caja/fondos/{id}`): exige saldo 0. Sin movimientos se borra; con movimientos queda `activo=false`, no se lista en ningún lado y su historial sigue. Su nombre queda libre.
- **Conteo** (`POST /caja/fondos/{id}/conteo {contado, nota?}`, `CajaDineroService::contar()`): cuenta una caja que no es la principal (esa se cuenta al cerrar/entregar). Guarda un movimiento `conteo` con la diferencia, que ajusta el saldo a lo contado; si cuadra, monto 0. En cajas `solo_admin` solo cuenta el admin.
- Los saldos NO se guardan: `CajaDineroService` los suma de los movimientos no cancelados. Todo lo que saca dinero bloquea la caja/fondo antes de leer el saldo. No se puede sacar más de lo que hay. Los movimientos no se borran, se cancelan (solo admin; no si el turno ya se cerró o si dejaría una caja en negativo).
- **Efectivo esperado al cerrar** = fondo inicial + ventas en efectivo + entradas − salidas (`CajaDineroService::resumenCaja()`). Usarlo siempre; no volver a sumar solo fondo + efectivo. `GET /caja/actual` lo devuelve como `efectivo_esperado`. El corte del día suma `entrada_cambio` y resta `dinero_caja.salidas_caja`.
- Usar `nombre_ventas` de `GET /caja/fondos`, no un texto fijo. Dos cajas no pueden llamarse igual (`exigirNombresDistintos`).
- `solo_admin` en un fondo: los demás pueden meterle dinero, pero no ven el saldo (`saldo: null`), ni los movimientos ajenos, ni sacan. Crear/editar/eliminar cajas: solo admin.
- Rutas (`can:gestionar caja`): `GET/POST /caja/fondos`, `PUT /caja/fondos/principal {nombre}`, `PUT/DELETE /caja/fondos/{id}`, `POST /caja/fondos/{id}/conteo`, `GET/POST /caja/movimientos`, `POST /caja/movimientos/{id}/cancelar`. `origen`/`destino` = id del fondo o `'ventas'` (turno abierto del usuario).
- Frontend: Configuración → Cajas (`TabCajas.jsx`, solo admin), `CajasDinero.jsx`, `MovimientoCajaModal.jsx` y `ContarCajaModal.jsx` en Caja (el renglón `Conteo.jsx` y `denominaciones.js` se comparten con Cerrar caja), hook `useFondosCaja`. En `CerrarCaja`, si hay más de una caja, "Tickets de gasto" (que suma el gasto al efectivo contado) se cambia por "Registrar un gasto que faltó": tener los dos contaría el gasto dos veces.
- **Pasar dinero al cerrar (2026-12-22)**: `POST /caja/cerrar` acepta `guardar {fondo_id, monto}` (monto ≤ contado). Registra el traspaso y cierra en la misma transacción; `efectivo_contado` de la caja queda en lo que se quedó (contado − monto) y la diferencia no cambia. En `CerrarCaja.jsx` se elige la caja y cuánto se queda (default: fondo mínimo de apertura). Con la principal cerrada no se puede mover su dinero.
- La pantalla Caja ya no tiene el botón "Registrar gasto" (decisión del dueño, 2026-12-22); el gasto solo se registra desde Cerrar caja ("Registrar un gasto que faltó").
- **Ver cómo se contó un turno (2026-12-22)**: ojito en Caja → Historial de cortes (`DetalleCorteModal.jsx`). `POST /caja/cerrar` y `/caja/entregar` aceptan `conteo: [{valor, cantidad}]` (opcional), guardado en `cajas.conteo` (JSON `{piezas, guardado, guardado_en}`, migración `2026_12_22_000001`). `GET /caja/cortes/{id}` devuelve el detalle: piezas, fondo, ventas en efectivo, entradas, salidas, `esperado`, `contado` y `diferencia`. Si al cerrar se pasó dinero a otra caja, `esperado`/`contado` son los de ANTES de pasarlo y `se_quedo` lo que quedó. Ahora respeta sucursal y dueño del turno (antes cualquier usuario del negocio podía abrir el de otro). Los turnos cerrados antes no tienen desglose, solo el total.
- No está conectado el fondo con que se abre caja (se sigue escribiendo a mano). Un abono en efectivo ya sube la caja (ver "Abonos de clientes y la caja"). Un pago a proveedor en efectivo ya baja la caja (ver "Pagos a proveedores y la caja"): no registrarlo además como gasto, se restaría dos veces.
- Test: `tests/Feature/CajaChicaGrandeTest.php`.

## Instalable de Windows desde superadmin (2026-12-20)
- Tabla global `desktop_releases` (en la lista KEEP de `tenants:reset`). Estados: `generando → borrador → publicada`, más `retirada` y `error`. Lógica en `DesktopReleaseService`; GitHub en `GithubDesktopBuilder`. Reemplazan a `DesktopInstallerService`/`DesktopInstallerController` y a `/superadmin/desktop-installer`.
- Generar lanza `.github/workflows/desktop-release.yml` del frontend (rama `main`). `desktop:sync` (cada minuto) encuentra la ejecución por el `uuid` en su nombre, baja el zip, compara el sha512 del `.exe` con `latest.yml` y lo deja en `storage/app/private/desktop-releases/{version}`. Requiere el cron del scheduler.
- `.env`: `GITHUB_DESKTOP_TOKEN` (clave *fine-grained* solo del repo del frontend, permiso Actions: Read and write; vence y hay que renovarla), opcionales `GITHUB_DESKTOP_REPO` y `GITHUB_DESKTOP_REF`.
- **`storage/app/public/desktop/latest.yml` lo escribe solo `escribirFeed()`**: es lo que leen los equipos. `stagingPercentage` = alcance parcial. No subir archivos ahí a mano. Se guardan las últimas 3 publicadas para poder frenar y para descargas parciales. La versión que ya estaba en el servidor se adopta sola al historial.
- Frenar vuelve a anunciar la versión anterior; un equipo ya actualizado no regresa. El alcance solo aumenta. El número de una versión frenada no se reutiliza.
- Rutas (superadmin): `GET/POST /superadmin/desktop-releases`, `POST …/subir`, `POST …/{id}/publicar {porcentaje: 10|25|50|100}`, `POST …/{id}/retirar`, `DELETE …/{id}`. El borrador se baja con enlace firmado de 2 h (`GET /desktop-releases/{id}/borrador`).
- `POST /desktop/license/validate` acepta `app_version` y actualiza la del equipo.
- **Orden**: desplegar primero el backend y después generar el instalable, para que la app nueva no llame rutas que aún no existen.
- Test: `tests/Feature/DesktopReleaseTest.php`.

## Metas de venta y reparto de dinero (2026-12-20)
- **Metas**: `config.pos.meta_diaria` / `meta_semanal` (sección de SUCURSAL, null = sin meta; Configuración → Punto de venta). `MetaVentaService` compara contra ventas no canceladas (total de ticket, crédito incluido) en días del negocio; la semana es lunes a domingo. `GET /api/metas/avance` (solo `auth`, sin permiso: el cajero la ve en el POS) → `{diaria, semanal}` con `meta, vendido, falta, porcentaje, cumplida, desde, hasta` o `null`. Frontend: `MetaVentaPOS` (barra del POS), `MetaVentaTarjetas` (Dashboard), `MetaVentaCierre` (Cerrar caja), hook `useMetaVenta` (refresca cada minuto y al cobrar, query `['metas-avance']`).
- **Reparto de dinero**: reparte lo vendido de un periodo (día, semana o rango) entre apartados. **Solo es registro: no mueve caja ni fondos.** Tablas `apartados_dinero` (por empresa: `tipo` deuda|gasto|ahorro, `regla` porcentaje|fijo, `valor`, `meta` = total de la deuda, `prioridad` 1 = más urgente, `activo`), `repartos_dinero` (por sucursal: `desde`, `hasta`, `vendido`, `repartido`, `nota`, `user_id`) y `reparto_dinero_items`.
- Base = todo lo vendido (decisión del dueño), no la ganancia. `RepartoDineroService::sugerir()`: en orden de prioridad cada apartado pide su % de lo vendido o su monto fijo; una deuda nunca pide más de lo que le falta; si ya no alcanza recibe lo que queda (`corto`). Sobrante = "libre". El usuario ajusta montos antes de confirmar.
- Lo pagado/juntado NO se guarda: se suma de `reparto_dinero_items` (`apartados()` → `acumulado`, `falta`, `liquidada`, `repartos_faltan` al ritmo promedio). Borrar un reparto regresa lo que se le dio a cada deuda. Un apartado con repartos no se borra: se desactiva.
- `registrar()` bloquea los repartos de la sucursal, rechaza fechas que se cruzan con otro reparto, montos que sumen más de lo vendido y abonos mayores a lo que falta de una deuda.
- Rutas: `can:ver reparto` → `GET /reparto/apartados|sugerencia|repartos`; `can:gestionar reparto` → `POST/PUT/DELETE /reparto/apartados`, `POST/DELETE /reparto/repartos`. Permisos nuevos dados a los roles `admin` en la migración `2026_12_20_000005`; los demás roles los asigna el dueño en Roles. No es módulo de plan: es submódulo de `reportes` (`Empresa::SUBMODULOS`).
- Test: `tests/Feature/RepartoDineroTest.php`.
- Reportes: `GET /api/reportes/general` devuelve `meta` (`MetaVentaService::periodo()`) del periodo consultado: semanal si son 7 días, si no diaria × días, o semanal proporcional si solo hay semanal. `null` con filtro de categoría/marca, con otra sucursal o sin metas.
- **Lo más vendido (2026-12-21)**: `GET /api/reportes/estrellas?fecha_inicio&fecha_fin&sucursal_id` (permiso `ver reportes` **o** `ver dashboard`, validado en `ReportesController::estrellas`; ruta fuera del grupo `can:ver reportes`). Devuelve `producto_piezas`, `producto_ingreso`, `categoria` y `marca` estrella (por dinero, con la categoría/marca ACTUAL del producto) con `porcentaje` del total de partidas, o `null`. Test en `ReportesCategoriaTest`.
- Reparto: si las fechas incluyen hoy, el frontend avisa que lo vendido después de confirmar no entrará (las fechas quedan cerradas) y ofrece "Repartir hasta ayer".
- **Orden de productos (2026-12-21)**: `GET /api/productos?orden=precio_desc|precio_asc|nombre` (default: más recientes). Siempre desempata por `id` para que la paginación no repita productos. Test: `ProductosOrdenTest`.
- **Kardex estilo Eleventa (2026-12-21)**: `GET /inventario/movimientos?q=` busca también por nombre del usuario, categoría o marca del producto y `referencia` (folio). `POST /api/inventario/ajuste {producto_id, existencia, motivo}` (`gestionar productos`, validado en `InventarioController::ajustar`): fija la existencia contada con `lockForUpdate`, queda como movimiento `ajuste` con referencia "Ajuste de inventario" y el motivo como nota; 422 si es la misma existencia o falta motivo; sincroniza Mercado Libre. Test en `KardexInventarioTest`.
- **Historial de cambios del producto y motivo obligatorio (2026-12-22)**: tabla `producto_cambios` (append-only: `cambios` JSON `[{campo, antes, despues}]` ya en texto, `origen`, `user_id`, `movimiento_id`). La escribe `HistorialProductoService` desde el observer de `Producto` (`updated`/`deleted`), venga de donde venga el cambio; **columna nueva de producto → agregarla a `HistorialProductoService::CAMPOS`**. La existencia no va ahí, sigue en el kardex; si ambos cambian dentro del mismo `InventarioService::con()`, `movimiento_id` los liga y `GET /inventario/movimientos` los trae en `cambios`. `GET /inventario/productos/{id}/cambios` (`ver inventario`). No hay historial anterior a esta versión. `PUT /productos/{id}`: `stock` ya es opcional (el formulario solo lo manda si cambió; antes guardar otra cosa pisaba lo vendido con el formulario abierto) y si cambia exige `motivo_stock` (422). Frontend: ojito en Kardex (`DetalleMovimientoModal.jsx`), pestaña "Cambios de datos" en `KardexProductoModal.jsx` (Productos → Ver historial), `ListaCambios.jsx`, `motivosAjuste.js`. Desplegar backend antes o junto con el frontend. Test en `KardexInventarioTest`.
- **Mi perfil (2026-12-21)**: `PUT /api/auth/perfil {name, email, password_actual?, password?, password_confirmation?}` (`AuthController::actualizarPerfil`, `throttle:10,1`, fuera de `check.trial`). Cambiar correo o contraseña exige `password_actual`; al cambiar contraseña borra los demás tokens del usuario (la sesión actual sigue). Test: `PerfilUsuarioTest`.
- Reparto: `vendido` trae `efectivo`, `tarjeta` y `credito` sumados desde `pagos` (igual que Cortes), no desde `ventas.tipo_pago`.
- **Gastos fijos con frecuencia (2026-12-21)**: `apartados_dinero.frecuencia` (`reparto` default | `semanal` | `mensual` | `bimestral`), solo con `regla=fijo` (con porcentaje se guarda `reparto`). Antes un fijo pedía el monto completo en CADA reparto (renta $1,700 cada semana). Ahora se junta poco a poco: `RepartoDineroService::ciclo()` da el ciclo que contiene el `hasta` del reparto (semana lun–dom, mes, bimestre ene–feb/mar–abr…); pide `valor × días transcurridos del ciclo / días del ciclo − lo juntado en el ciclo` (se pone al corriente si se saltaron repartos), nunca más de lo que falta al ciclo. Lo juntado = items de repartos cuyo `hasta` cae en el ciclo. `apartados` y cada item de `sugerencia` traen `ciclo {desde, hasta, juntado, falta, dias}`. Test en `RepartoDineroTest`.
- **Venta libre (2026-12-21)**: `venta_items.producto_id` ahora nullable (migración `2026_12_21_000001`). `POST /api/ventas` acepta renglones `{nombre, precio_unitario, costo_unitario?, cantidad}` sin `producto_id`: no crea producto ni mueve inventario/kardex, no se valida stock, cancelar no regresa nada. Cuenta en total, caja, corte (leftJoin → "SIN PROVEEDOR"), reportes y metas. `productos-top` agrupa por nombre y marca `libre: true`; `estrellas` no la elige como producto estrella. CFDI usa clave SAT genérica (`producto?->`). **Código que lea `venta_items` debe aceptar `producto_id` null** (usar `?->` y `leftJoin`). Test: `VentaLibreTest`.
- **Bug resuelto: no se guardaban los ajustes de Punto de venta (2026-12-21)**: desde que se agregaron las reglas `pos.meta_diaria`/`pos.meta_semanal` (commit de metas), `$request->validate()` devolvía de `pos` SOLO esas llaves y descartaba fondo mínimo de apertura, IVA, descuento máximo y métodos de pago (respondía 200 "guardado" sin cambiar nada). Fix en `ConfiguracionController::update()`: después de validar, `$data['pos'] = $request->input('pos')`. **Regla**: al agregar una regla anidada `seccion.campo` a una sección libre, tomar la sección completa del request; `validated()` solo conserva las llaves con regla. Test: `RepartoDineroTest::test_guardar_pos_conserva_todos_los_campos_no_solo_las_metas`.
- **Bug resuelto: Abrir caja siempre pedía $1,000 al cajero (2026-12-21)**: `AbrirCaja.jsx` leía el mínimo de `GET /configuracion`, que exige `gestionar configuracion`; a quien no lo tiene le respondía 403 y caía al default 1000. Nuevo `GET /api/caja/apertura` → `{fondo_minimo_apertura}` (mismo valor que valida `CajaController@abrir`, sin permiso de configuración). Test en `CajaAperturaMinimoTest`.
- **Ventas de día anterior por permiso (2026-12-21)**: ya no es solo admin. Permiso `ventas dia anterior` (`VentaController@store` usa `can()`; admin pasa por `Gate::before`). La migración `2026_12_21_000002` lo da a los roles `admin` y a todos los que tienen `realizar ventas`; el dueño lo quita en Roles (grupo Punto de Venta). Test en `VentaDiaAnteriorTest`.
- **Pagos a proveedores con fecha y hora (2026-12-21)**: `POST/PUT /api/pagos-proveedores` aceptan `fecha` (fecha y hora en la zona del negocio, p. ej. `2026-12-20T09:30`), guardada en `created_at` porque el listado, el filtro por día y el corte (`CortesController` resta los pagos del día) ya cuentan por esa columna. Sin `fecha` = ahora. 422 si es futura (más de 5 min) o de hace más de un año. Test: `PagoProveedorFechaTest`.
- **Pagos a proveedores: solo fecha (2026-12-21)**: el frontend manda solo el día (`Y-m-d`). `PagoProveedorController::fechaPago()`: hoy = ahora, otro día = 12:00 del negocio, y al editar sin cambiar el día conserva la hora original. Sigue aceptando `Y-m-d\TH:i`.
- **Bug resuelto: "Ingresos por día" ponía las ventas de días anteriores en el día de captura (2026-12-21)**: `ventas-por-dia` agrupaba por `venta_items.created_at`, que en ventas capturadas después es la fecha de captura (todo salía en un solo punto de hoy). Ahora `ReportesController::FECHA_VENTA` (subconsulta a `ventas.created_at`) se usa para agrupar y para `ultima_venta` de productos por categoría. **Regla**: el día de una partida es el de su venta; no usar `venta_items.created_at` para fechas. Test: `VentaDiaAnteriorTest::test_reporte_por_dia_usa_el_dia_de_la_venta_no_el_de_captura`.
- **Corte por semana o rango (2026-12-21)**: `GET /api/cortes/periodo?fecha_inicio&fecha_fin&cajero_id` (`can:ver cortes`, `CortesController::periodo`, máximo 92 días). Devuelve totales (`num_ventas`, `efectivo`, `tarjeta`, `credito`, `ventas_totales`, `pagos_clientes`, `pagos_proveedores`, `entradas_caja`, `salidas_caja`, `efectivo_neto`), `por_dia[]` con los mismos campos por cada día (días sin movimiento incluidos) y `ventas_departamento`. Mismas fuentes que el corte del día (pagos por método, abonos, pagos a proveedores, movimientos de caja). **El fondo inicial no se suma**: es el mismo efectivo que pasa de un día a otro. `efectivo_neto` = efectivo + abonos + entradas − pagos a proveedores − salidas. Test en `VentaDiaAnteriorTest`.
- **Reparto resta pagos a proveedores (2026-12-21)**: `RepartoDineroService::vendido()` agrega `pagos_proveedores` (del periodo y sucursal) y `disponible = max(0, total − pagos_proveedores)`. La sugerencia reparte `disponible` (los porcentajes se siguen calculando sobre lo vendido, pero nunca más de lo que queda) y `registrar()` rechaza repartir más que `disponible`. `repartos_dinero.vendido` sigue guardando el total vendido. Test: `RepartoDineroTest::test_pagos_a_proveedores_se_restan_de_lo_que_se_reparte`.
- **Entregar caja en cambio de turno (2026-12-21)**: `POST /api/caja/entregar {efectivo_contado, efectivo_entregado?, recibe_user_id, notas?}` cierra la caja actual con el conteo (misma lógica que `cerrar`, ahora en `CajaController::cerrarCaja()`) y en la MISMA transacción abre la caja de quien recibe con `fondo_inicial = efectivo_entregado` (default = contado; difiere si el conteo incluye tickets de gasto). Columnas nuevas (migración `2026_12_21_000003`): `cajas.entregada_a` (user) en la que se cierra y `cajas.recibida_de_caja_id` en la que se abre. 422 si quien recibe es uno mismo, de otro negocio, superadmin o (modo individual) ya tiene caja abierta en la sucursal. No valida el fondo mínimo de apertura: el fondo es lo que se entregó. `GET /api/caja/receptores` lista usuarios del negocio con `tiene_caja_abierta`. `GET /caja/cortes` agrega `entregada_a_nombre`. Test: `CajaEntregaTurnoTest`.

## Compartir corte por enlace (2026-12-22)
- `POST /api/cortes/compartir` (`can:ver cortes`) `{tipo: dia, fecha}` o `{tipo: periodo, fecha_inicio, fecha_fin}` + `cajero_id?` → `{url, expira_at}`. La URL es del frontend (`FRONTEND_URL/corte/{token}`).
- `GET /api/cortes-compartidos/{token}`: PÚBLICO, sin sesión. Tabla `cortes_compartidos`: guarda una COPIA del corte (`datos`), no los filtros. Así el enlace no da acceso a otros días ni cambia después, y la ruta pública no toca datos del tenant. No convertirlo en consulta en vivo.
- Vence a los 30 días (`CorteCompartido::DIAS_VIGENCIA`); vencido o inexistente responde 404 y una tarea diaria borra los vencidos.
- WhatsApp se abre con `wa.me` (el usuario elige el contacto): no usa el módulo WhatsApp ni la sesión QR.
- Test: `tests/Feature/CorteCompartidoTest.php`.
- PDF: `GET /api/cortes-compartidos/{token}/pdf` (público, vista `resources/views/cortes/pdf.blade.php`, DomPDF, carta). Sale de la misma copia guardada. Un campo nuevo del corte se agrega también ahí.

## Devoluciones y cambios de piezas (2026-12-23)
- Una devolución es una **venta en negativo**: fila en `ventas` con `devolucion_de_id`, folio `D-…` (consecutivo propio), y partidas, pagos y total negativos; `venta_items.origen_item_id` apunta a la partida devuelta. Lleva la fecha en que ocurre: resta en el corte, reportes, metas y reparto de ese día y no cambia días pasados. La venta original no se modifica.
- **Regla**: las SUMAS sobre ventas/partidas/pagos ya la restan solas; todo lo que CUENTE ventas debe filtrar `whereNull('devolucion_de_id')`. Código que lea `cantidad` o `total` debe aceptar negativos.
- Lógica en `DevolucionService`: `calcular()` (también la vista previa) y `registrar()` (bloquea la venta). Regresa lo que se pagó, con descuentos y canje de puntos prorrateados sobre lo devuelto acumulado (pieza por pieza suma lo mismo que todo junto). En crédito primero baja la deuda de esa venta y solo regresa lo ya abonado. Ajusta puntos ganados y canjeados.
- Sale de la caja ABIERTA de quien devuelve, no de la caja de la venta. Efectivo exige caja abierta y saldo suficiente. `cambio: true` no exige saldo: el dinero se toma a cuenta en la venta nueva. `tarjeta` solo si la venta se pagó con tarjeta (la devolución en la terminal se hace aparte).
- `regresar_stock: false` por partida para piezas dañadas. Kardex: tipo `devolucion`.
- Rutas (`can:cancelar ventas`): `POST /ventas/{id}/devolucion` y `/devolucion/previa`. Una venta con devoluciones no se cancela, y una devolución tampoco. Las ventas creadas desde cotización (sin pagos) no se devuelven.
- Venta facturada: hay que cancelar antes el CFDI. Después se factura solo lo que quedó (`buildNormalizedInvoice` resta lo devuelto); el UUID cancelado queda en `notas` y en Fiscor la referencia es `venta-{id}-d{n}`.
- Reportes `por_pago`: las ventas mixtas se reparten por sus pagos (antes no aparecían en ningún método).
- Test: `tests/Feature/DevolucionTest.php`.

## Precio de mayoreo por cantidad (2026-12-23)
- Opcional. Aplica si el producto tiene `precio_mayoreo` menor a `precio` y hay un mínimo de piezas: `productos.mayoreo_desde` (vacío/0 = usar el general) o `config.inventario.mayoreo_desde` del negocio (null = no lo usa). Sin mínimo no cambia nada: muchos productos importados ya traen `precio_mayoreo` sin que el negocio lo use.
- `GET /productos` y `agregar-stock` devuelven `mayoreo_minimo` ya calculado (`Producto::mayoreoMinimo()`), null si no aplica. El frontend no debe leer la configuración para esto: el cajero no tiene permiso y recibe 403.
- El precio lo elige el POS por renglón (mismo producto) y llega como `precio_unitario`. Una devolución regresa lo que se pagó; no recalcula el precio de las piezas que se quedan.
- Test: `tests/Feature/MayoreoTest.php`.

## Pago mixto: efectivo + tarjeta (2026-12-23)
- `POST /api/ventas` con `tipo_pago=mixto` exige `pagos` con una parte en efectivo y otra con tarjeta que sumen exactamente el total (422 si no). El crédito no entra en un mixto. El efectivo se guarda primero: los tickets ponen ahí el cambio.
- **Bug resuelto**: `actualizarCaja()` sumaba todo el mixto a `cajas.total_efectivo` (y así lo restaba al cancelar). Ahora reparte por `pagos`. Para totales por método usar siempre `pagos`, no `ventas.tipo_pago`.
- CFDI de una venta mixta: forma de pago del método con mayor monto, en todos los PAC (antes salía `99`).
- Reportes con filtro de categoría/marca: las partidas de una mixta se reparten en proporción a sus pagos.
- Devolución: a la tarjeta no se regresa más de lo que se cobró con ella (`puede_tarjeta` en la vista previa); si no alcanza, va en efectivo.
- Test: `DevolucionTest::test_pago_mixto_va_a_cada_metodo_y_se_devuelve_o_cancela`.

## Primeros pasos y meta del periodo (2026-12-23)
- `GET /api/primeros-pasos` (solo `auth`, `PrimerosPasosController`): cada paso de "Configura tu negocio" según lo que existe en el negocio (datos o logo, producto, alguna caja aunque esté cerrada, venta, más de un usuario). **Bug resuelto**: vivía solo en `localStorage`, así que en otro navegador o equipo salía pendiente lo ya hecho.
- `meta` de `GET /reportes/general` trae `base` (`semanal` | `diaria` | `proporcional`), `monto_base` y `dias`, para explicar en pantalla de dónde sale la cifra. La regla no cambió: 7 días = meta semanal; otro periodo = meta diaria × días.

## Evolución del inventario (2026-12-23)
- `GET /api/reportes/evolucion-inventario?fecha_inicio&fecha_fin&sucursal_id` (`can:ver reportes`, `EvolucionInventarioService`): valor del inventario (piezas, costo, venta, ganancia potencial) al cierre de cada día y qué lo movió: `compras`, `nuevos`, `vendido` y `otros` (lo que falta para cuadrar: mermas, conteos, cambios de precio, borrados, Mercado Libre). Siempre se cumple inicio + compras + nuevos − vendido + otros = fin. Máximo 366 días; `null` si no hay datos.
- Tabla `inventario_diario`: foto por sucursal, tomada a las 00:05 del negocio (`foto-inventario`, requiere el cron del scheduler) con los precios de ese día. Un día sin foto se reconstruye desde el kardex a precios actuales (`aproximado: true`). Antes del kardex (2026-12-15) no hay datos.
- **Subir existencias a mano (`ajuste` positivo) cuenta como compra** (decisión del dueño), salvo con un motivo de `MOTIVOS_NO_COMPRA`. Si se agrega un motivo rápido que no sea compra en `motivosAjuste.js` (frontend), agregarlo también ahí.
- `nuevos` = alta de productos con existencia e importación de Excel. La existencia que ya había al activar el kardex no cuenta como entrada.
- Test: `tests/Feature/EvolucionInventarioTest.php`.

## Promociones (2026-12-23)
- Tabla `promociones` (por sucursal, como categorías y marcas): `tipo` `nxm` (3x2) | `precio_fijo` ("2 por $150") | `porcentaje`; `aplica_a` todo|productos|categorias|marcas + `ids`; `fecha_inicio`, `fecha_fin` (null = sin término), `activo`.
- **El cálculo está solo en el frontend** (`utils/promociones.js`) para que funcione sin conexión. La venta manda el ahorro dentro de `items.*.descuento` y cuál se usó en `items.*.promocion_id`; se guarda con el nombre (`venta_items.promocion`), que sigue si se borra la promoción. Un id que ya no existe o es de otro negocio se ignora, no rechaza la venta.
- Reglas (decisión del dueño): no se suman con mayoreo ni con descuento a mano, se cobra lo más barato; en un 3x2 se regalan las piezas más baratas y se pueden combinar productos; cada pieza entra en una sola promoción. No aplican a venta libre, precio escrito a mano, cotizaciones ni pedidos. En ventas de días anteriores cuenta la fecha de la venta.
- El ahorro se reparte entre las piezas del grupo según su precio: al devolver una se regresa lo que se pagó por ella. No se recalcula la promoción con las piezas que se quedan.
- `GET /api/promociones/pos` solo pide sesión (la necesita el cajero). Lo demás, permiso `gestionar promociones` (la migración lo da a `admin` y a quien tenía `gestionar productos`). No es módulo de plan: es submódulo de `productos` (`Empresa::SUBMODULOS`).
- **Bug resuelto: el subtotal de los tickets no cuadraba con descuento**: `ventas.subtotal` ya trae restados los descuentos de línea, y el ticket decía "Subtotal 90, Descuento −10, Total 90". Los tickets muestran `total + descuento − impuesto`. No usar `venta.subtotal` como "antes de descuento".
- **Por monto de compra (2026-12-23)**: tipo `compra_minima`: desde `minimo` pesos, `porcentaje` o `monto` fijo (uno de los dos; el monto, una vez por venta). El mínimo se compara con lo que pagaría el cliente por las piezas a las que aplica, sin contar las que ya usaron otra promoción. Se prueba tomando toda la venta y dejándola al final, y se cobra lo más barato. Se puede tener varias (desde $500, desde $1,000).
- **Un tipo nuevo de promoción rompe el POS de las apps de Windows ya instaladas**: `GET /promociones/pos` solo manda `compra_minima` si se pide con `?compra_minima=1` (las 1.0.11 y anteriores no la reciben). Hacer lo mismo con cualquier tipo futuro.
- `GET /api/desktop-releases/version` (público): versión publicada, para el pie del menú de la web.
- Test: `tests/Feature/PromocionesTest.php`.

## Kits (2026-12-23)
- Un kit es un producto con `es_kit` que se arma con piezas de otros (`producto_kit`: `kit_id`, `producto_id`, `cantidad`). **No tiene existencias, costo ni proveedor propios**: en la BD su `stock` siempre es 0 (lo fuerza `Producto::saving`), para que nunca se cuente doble en valor de inventario, evolución o reportes.
- `KitService::enriquecer()` pone en las respuestas (`GET /productos`, `/productos/{id}`, reportes por categoría) `stock` = cuántos se pueden armar, `precio_compra` = costo de sus piezas y `componentes`. No guardar un modelo enriquecido. Código nuevo que devuelva productos con stock debe llamarlo.
- Vender descuenta cada pieza (kardex `venta`, nota "En el kit …") y valida sumando toda la venta, porque un producto puede ir suelto y dentro de un kit. `venta_items.componentes` guarda qué llevaba el kit: cancelar y devolver regresan eso (`KitService::piezasDe()`), aunque el kit se haya editado después.
- `POST /api/kits`, `PUT /api/kits/{id}` (`gestionar productos`). Listar, vender, etiquetas, promociones y eliminar: como cualquier producto. Mínimo 2 piezas, sin kits dentro de kits y con productos de la misma sucursal.
- No se surten ni se ajustan (422). Pantallas que mueven existencias piden `GET /productos?kits=sin` (`solo` = únicamente kits). No se puede eliminar un producto que está en un kit. No se publican en Mercado Libre (ML ya tiene sus propios kits en `producto_meli_kits`, que son otra cosa).
- Test: `tests/Feature/KitsTest.php`.
- Tickets (vista, térmico por red y WhatsApp) listan lo que lleva cada kit con `VentaItem::contenidoKit()`; en el frontend, `escpos.js`, `printTicket.js` y el detalle de Ventas leen `item.componentes`. Un kit se devuelve completo, no por pieza.

## Ventana "Qué hay de nuevo" en la app de Windows (2026-12-23)
- Muestra las `notas` de la versión que se escriben en superadmin → Instalable. `GET /api/desktop-releases/novedades?version=&desde=` (público; son las mismas notas de `latest.yml`) devuelve solo versiones publicadas, incluidas las que el equipo se saltó.
- Frontend: `DesktopNovedades.jsx` (cuándo sale) y `NovedadesModal.jsx` (la ventana, también usada por "Ver cómo se verá"). Sale una vez por computadora (`localStorage` `novedades-version`), con sesión iniciada y sin productos en una venta. Existe desde la versión siguiente a la 1.0.8.
- Formato de las notas: un renglón por novedad, `- Título: explicación`.

## Qué comprar, pedidos a proveedores y mercancía estancada (2026-12-23)
- Inventario → **Qué comprar** (`ComprarTab.jsx`) y **Estancada** (`EstancadaTab.jsx`). Lógica en `ComprasService`, rutas en `ComprasController`; permisos validados ahí: compras y pedidos = `registrar entradas` o `gestionar productos`; estancada = `ver inventario` o `gestionar productos`.
- `GET /api/inventario/compras?dias_venta=14|30|60|90&dias_compra=7`: ritmo = piezas vendidas ÷ días que se pudo vender (descuenta días agotado, antes del alta y antes de empezar a usar el sistema; mínimo 7). A pedir = lo mayor entre ritmo × días a cubrir y el stock mínimo, menos existencia y lo que viene en camino. Un agotado sin ventas en el periodo no se sugiere, solo se cuenta.
- "Vendido" (`ComprasService::vendido()`): fecha de la VENTA, sin canceladas, menos devoluciones; un kit cuenta como venta de sus piezas (`venta_items.componentes`) y Mercado Libre sale del kardex porque no crea ventas.
- **Pedidos** (`pedidos_proveedor`, folio `C-000001`, estados `pendiente|recibido|cancelado`): `GET/POST /api/inventario/pedidos-proveedor`, `POST …/{id}/recibir`, `POST …/{id}/cancelar`. No mueven existencias hasta recibirlos: ahí se crea UNA entrada de mercancía (`registrarEntrada`) y el pedido se cierra aunque llegue incompleto (lo que faltó vuelve a sugerirse). No confundir con `pedidos`, que son de clientes. WhatsApp se abre con `wa.me`, no usa el módulo.
- `GET /api/inventario/estancada?dias=30|60|90|180`: con existencia y sin ventas en ese tiempo. No cuenta lo dado de alta después ni lo que se había acabado y volvió a llegar en el periodo. "Crear promoción" abre Promociones con esos productos elegidos (`location.state.productos`).
- `MercadoLibreService::syncExistencias($ids)`: usarlo después de cualquier entrada de mercancía, fuera de la transacción.
- **Productos negados (2026-12-23)**: lo que un cliente pidió y no había. Tabla `productos_negados` (`producto_id` null = no está en Productos; `piezas` y `veces` se acumulan mientras esté pendiente; `cerrado_at`). `GET/POST /api/inventario/negados`, `POST …/{id}/quitar`. Lo anota cualquiera que venda (`realizar ventas`); quitar, quien surte. Un nombre igual al de un producto se liga solo.
  - Entran en `inventario/compras` aunque no tengan ventas: a pedir es al menos lo que pidieron. Los que no están en Productos no caben en un pedido a proveedor (lleva `producto_id`): salen en el Excel.
  - Se cierran solos cuando llega mercancía (`InventarioService::registrarCambio`: alta, entrada, ajuste o importación con existencia; no por cancelación ni devolución), también si se da de alta un producto con el mismo nombre.
  - **"Ya fui a surtir" (2026-12-27)**: `YaSurtiModal.jsx` quita de una vez los negados que se consiguieron; no mueve existencias. Bajar el Excel marca los que iban en él (`productos_negados.lista_at`, `POST /inventario/negados/lista`) y `GET /inventario/negados` devuelve `lista`: `si` | `nuevo` (lo pidieron después) | `no` (quedó de antes) | `null` (nunca han bajado una lista). Solo `si` y `null` salen marcados.
    - `POST /inventario/negados/surtir {negados: [{id, veces}]}`: si volvieron a pedir uno mientras tanto, `veces` ya no coincide y no se quita. Los que no se consiguieron quedan pendientes y sin marca de lista. No borrarlos solos al bajar el Excel: se perdería lo que no se encontró.
  - Frontend: `NegadoModal.jsx` (botón "Negado" del POS, búsqueda sin resultados, producto agotado y Qué comprar), `utils/negados.js` (`conNegados` los une a la lista de surtido). `ExportarListaModal.jsx` es el único que baja ese Excel (Productos y Qué comprar). Desde Productos con filtros o selección no se agregan los que no están dados de alta.
  - **Agregar producto** (`AgregarProductoModal.jsx`): suma a la lista productos que el cálculo no pide, aunque tengan existencias (empiezan en 1 pieza). Entran al Excel y al total. Cada renglón y cada proveedor tienen casilla: sin palomita el producto sigue a la vista, apagado, y no entra al Excel ni al total. El menú "Qué incluir" (`MenuSurtir.jsx`) marca o desmarca grupos: todos, agotados, con existencia, de 1, 2 o 3+ piezas. Ambas cosas viven solo en la pantalla: no se guardan.
  - **Se quitó el botón "Hacer pedido"** (decisión del dueño, 2026-12-23): al hacerlo la lista quedaba vacía y confundía. No volver a ponerlo sin que lo pida. La sección "Pedidos en camino" solo aparece si quedó algún pedido pendiente (recibir, enviar o cancelar); los endpoints siguen.
- Test: `tests/Feature/ComprasTest.php`.

## Detector de fugas: QUITADO (2026-12-23)
- El dueño pidió quitarlo el mismo día que se publicó (pantalla, aviso del Dashboard, `GET /api/fugas` y permiso `ver fugas`). No volver a agregarlo sin que lo pida. El código está en el historial de git (backend `8ca6920`, frontend `4bd164a`).
- Se conserva `ventas.cancelada_at`: cuándo se canceló (`created_at` es cuándo se vendió). Todo código que cancele una venta debe llenarla.

## La configuración se lee desde cualquier perfil (2026-12-23)
- **Bug resuelto**: el logo y el nombre del negocio solo los veía el admin. `GET /api/configuracion` exigía `gestionar configuracion` y a los demás les respondía 403; por lo mismo el vendedor tampoco tenía el ticket configurado (la impresión fallaba), ni puntos, descuento máximo, envío por WhatsApp o stock mínimo del negocio.
- Ahora leerla solo pide sesión. Sin el permiso, `ConfiguracionController::PUBLICA` (lista cerrada) decide qué se manda: nunca contraseñas SMTP ni llaves de facturación. **Un ajuste nuevo que necesiten el POS u otra pantalla se agrega ahí**; `pos`, `impresion`, `ticket`, `loyalty` e `inventario` van completas, así que no guardar secretos en ellas. Guardar cambios sigue pidiendo el permiso.
- El estado de WhatsApp en vivo (`/whatsapp/status`) sigue siendo de quien configura; el POS de los demás usa el último estado guardado.
- Test: `tests/Feature/ConfiguracionPublicaTest.php`.

## Pagos a proveedores y la caja (2026-12-23)
- **Bug resuelto**: un pago en efectivo no bajaba lo que debía haber en la caja y al cerrar salía como faltante. Ahora `pagos_proveedores.caja_id` dice de qué turno salió y `CajaDineroService::resumenCaja()` lo resta (`pagos_proveedores` en `GET /caja/actual` y en el detalle del turno). No crea un movimiento de caja: el corte lo restaría dos veces.
- `POST/PUT /pagos-proveedores` acepta `caja_id`: id = salió de esa caja abierta; `null` = no salió de la caja (`fuera_de_caja`). Si no viene, un pago nuevo usa la caja abierta de quien registra o, si no tiene, la única abierta de la sucursal; con varias no adivina. Un pago de un día anterior al turno no se liga. No se puede pagar más de lo que hay. Corregir un pago de un turno cerrado no cambia el cierre: sale como "cambios después".
- `GET /pagos-proveedores` devuelve también `cajas` (abiertas, con `sugerida`).
- **Bug resuelto**: el corte restaba del efectivo todos los pagos a proveedores, también tarjeta y transferencia. Ahora solo efectivo que no sea `fuera_de_caja` (cambia el total de cortes pasados que tenían esos pagos). En el corte por periodo `pagos_proveedores` es solo lo de la caja y `pagos_proveedores_otros` lo demás. El reparto sigue restando todos.
- Entregar caja: el botón queda deshabilitado ("Elige a quién entregas") hasta elegir quién recibe (decisión del dueño).
- Test: `tests/Feature/PagoProveedorCajaTest.php`.
- **Bug resuelto: el corte del día sumaba dos veces las ventas de un turno entregado (2026-12-23)**: usaba como fondo inicial el del último turno, que ya trae el efectivo del anterior. Ahora `CortesController::hoy` sigue `recibida_de_caja_id` hasta el primer turno del día (dentro del filtro de cajero). Test en `CajaEntregaTurnoTest`.
- **Reparto: fechas ya repartidas (2026-12-23)**: al elegir un periodo que ya tiene reparto, `Reparto.jsx` muestra lo guardado ("Ya repartiste…") y ofrece los días pendientes; no enseña montos ni botón de confirmar, porque parecía que se podía repartir otra vez. `GET /reparto/apartados` agrega `ciclo_anterior` (misma forma que `ciclo`, null si nunca ha recibido dinero) para que al empezar una semana en $0 se vea lo repartido la pasada. Test en `RepartoDineroTest`.

## Filtro por empleado en Ventas y Reportes (2026-12-24)
- `user_id` (quien registró la venta) en `GET /ventas` y en `reportes/general`, `ventas-por-dia`, `productos-top`, `categorias`, `marcas` y `estrellas`; se combina con los demás filtros. Lista para el selector: `GET /reportes/empleados` (`ver ventas` o `ver reportes`), solo quienes tienen ventas; no usar `/usuarios`, que exige `ver usuarios`.
- Con empleado no hay meta (`null`) y la pantalla oculta inventario, crédito pendiente y abonos: no son de una persona (los abonos anteriores al 2026-12-26 no guardan quién los recibió). Una devolución se resta a quien la registró.
- Las pruebas corren en SQLite, que NO falla con una columna inexistente entre comillas (la toma como texto): revisar que la columna exista en MySQL antes de filtrar por ella.
- Test en `ReportesCategoriaTest`.

## Kardex por producto en pesos (2026-12-24)
- `GET /api/inventario/productos/{id}/kardex` acepta `tipo`, `fecha_inicio`, `fecha_fin`, `orden=asc|desc` (default desc) y `per_page` (máx. 200). `resumen` respeta esos filtros y agrega `entradas_costo` y `salidas_costo`; `producto` agrega `categoria`, `marca`, `minimo` (propio o el general del negocio), `es_kit` y `eliminado`. `resumen.stock` siempre es la existencia actual.
- Un movimiento sin `costo_unitario` se valúa con el precio de compra actual.
- Test en `KardexInventarioTest`.

## Reportes: ganancia por categoría, por día y ventas por cliente (2026-12-24)
- `GET /api/reportes/categorias` y `/marcas` agregan `ganancia` y `margen`, respetan `categoria_id`/`marca_id` e incluyen lo que no tiene categoría o marca (y las ventas libres) con id `null`, para que la suma cuadre. Suman partidas: puede haber diferencia con los ingresos por impuestos o descuentos a toda la venta. `ventas-por-dia` agrega `ganancia`.
- `GET /api/reportes/clientes` (`ver reportes`): los 50 que más compraron, con `compras` (sin contar devoluciones), `total` (devoluciones ya restadas), `promedio` y `ultima_compra` (de siempre, no solo del periodo), más `sin_cliente`.
- Con periodos largos ("Este año") `general` lee filas sin modelos y usa `whereIntegerInRaw`: MySQL no acepta más de 65,535 parámetros por consulta. No volver a `whereIn` con ids de ventas.
- Test en `ReportesCategoriaTest`.
- **Horas, empleados y proveedor (2026-12-24)**, todos con `ver reportes`:
  - `GET /api/reportes/horas`: ventas por día de la semana y hora del negocio. No resta devoluciones. Las capturadas después (`capturada_at`) cuentan en el día, no en la hora (`sin_hora`). `promedio` divide entre las veces que cayó ese día en el periodo, desde la primera venta y sin días futuros.
  - `GET /api/reportes/por-empleado`: por `ventas.user_id`; una devolución se resta a quien la registró.
  - `GET /api/reportes/proveedores`: por el proveedor PRINCIPAL actual, igual que Cortes.

## Ticket de venta: un solo diseño (2026-12-25)
- **Bug resuelto**: el ticket impreso no se parecía al configurado. Vista previa, navegador, USB y red tenían cada uno su propio diseño y varios ajustes no hacían nada.
- El diseño vive solo en `ventas-frontend/src/utils/ticketLayout.js` (`lineasTicket()`): líneas ya cortadas al ancho (32 caracteres en 58 mm, 48 en 80 mm). La vista previa, el navegador y las térmicas pintan esas mismas líneas. **Un dato nuevo del ticket se agrega ahí**, y aparte en el PDF de WhatsApp (`resources/views/ticket/venta.blade.php`).
- Con red, USB del servidor o Windows el frontend manda el ticket armado (`datos`, base64) a `POST /ventas/{id}/imprimir-termico`. `VentaController::imprimirTicketTermico()` queda solo para apps instaladas que no lo mandan.
- **Imprimir desde el servidor queda apagado en producción** (`IMPRESION_SERVIDOR`, `config('app.impresion_servidor')`): la dirección la escribe cada negocio, y con ella se podía escribir en archivos del servidor o llegar a sus servicios internos. Todo pasa por `App\Support\ConectorImpresora`; no crear conectores en otro lado. En la nube se imprime con navegador o USB directo.
- `GET /configuracion/logo` (solo sesión) entrega el logo como archivo: la URL de `/storage` no manda CORS y el USB necesita leer la imagen. `POST /configuracion/prueba-impresion` imprime la prueba.
- Acentos en térmicas: tabla CP850 (`bytesTexto` en `escpos.js`), nunca `TextEncoder`. Aplica también a cortes y etiquetas.
- Los importes por producto van antes de descuento para que sumen el Subtotal; con "Mostrar descuento" apagado van ya rebajados. Un pie borrado llega como `null` y sale vacío: no usar `??` con el texto de fábrica.
- Se quitaron ajustes que no hacían nada: imprimir automáticamente (al cobrar ya se pregunta), velocidad, QR, y el logo y pie repetidos en Impresión.
- Test: `tests/Feature/TicketVentaTest.php`.

## Venta a granel: kilo, litro y metro (2026-12-26)
- `productos.unidad`: `pieza` (default) o a granel `kg` | `litro` | `metro`. Solo a granel hay fracciones; por pieza el servidor responde 422. Existencias con 3 decimales; `venta_items.cantidad` con 5, para que "$50 de jamón" cobre exactamente $50. `venta_items.unidad` guarda cómo se vendió (null = pieza).
- **No usar `(int)`, `parseInt` ni `integer` con cantidades o existencias.** Backend: `App\Support\Cantidad` (`num`, `exigir`, `texto`) y `CantidadCast`; frontend: `utils/cantidad.js`. Un valor sin fracción sigue siendo entero (5, no 5.0), así nada cambia para quien vende por pieza.
- POS: un producto a granel abre `PesoModal` (peso o dinero, uno calcula al otro). El importe de cada renglón se redondea a centavos igual en los dos lados (`centavos` / `round`).
- **Etiquetas de báscula**: EAN-13 que empieza con 2 = prefijo (2) + producto (5) + peso en gramos o precio en centavos (5) + verificador. Se busca primero el código tal cual y luego un producto a granel cuyo código de barras sea ese número (`GET /productos?bascula=12`). `config.pos.bascula`: `peso` (default) | `precio`. No se ha probado con una báscula real. No se lee el peso de una báscula conectada.
- No aplica a granel: kits, 3x2, "2 por $150" y el mínimo general de mayoreo (sí el propio del producto). El % de descuento y la promoción por monto sí. En un ticket, 1.25 kg cuenta como una pieza.
- Factura: KGM, LTR o MTR si el producto no tiene clave de unidad propia. Mercado Libre recibe solo la parte entera, y esa diferencia no se toma como cambio de existencia.
- Las apps de Windows 1.0.13 y anteriores venden estos productos solo por unidad completa: avisar antes de usarlo con ellas.
- La migración `2026_12_26_000001` no se debe revertir después de vender a granel: redondearía existencias y ventas.
- Test: `tests/Feature/VentaGranelTest.php`.

## Cobro exprés y escaneo al instante (2026-12-26)
- **Al terminar de cobrar** (`CobroListoModal.jsx`): botones de billetes (`billetesPara`), cambio en grande, Enter = listo sin ticket, F12 = imprimir, F9 = facturar. Escanear ahí cierra la ventana y mete el producto en la venta del siguiente cliente (si queda otra venta pendiente con productos, abre una nueva). El lector se reconoce por su velocidad (`crearLector` en `utils/cobro.js`); por eso ahí no debe haber atajos con letras o números.
- Imprimir ya no detiene la caja: la ventana se cierra y el ticket sale aparte. Facturar es un botón de esa ventana; antes se preguntaba después de cada venta.
- **Escaneo**: el POS guarda el catálogo de la sucursal (`useCatalogoPos`) con `GET /api/productos/catalogo-pos` y busca ahí primero. Va al servidor si el código no está, si parece agotado o si el catálogo tiene más de 2 minutos sin ponerse al día (podría cobrar un precio viejo). Al cobrar, el servidor valida existencias como siempre.
- `catalogo-pos`: solo campos para vender, en partes de 1,000 (`siguiente` → `despues`). Con `desde` (la `hora` de la respuesta anterior) manda solo cambios y `quitar` = ids que ya no se venden. Se pide cada 45 s y después de cada venta; completo cada 30 min. **Un cambio de producto hecho sin Eloquent debe actualizar `updated_at`**, si no el POS tarda hasta 30 min en verlo. Un campo que el POS necesite para vender se agrega al `select` de `ProductoController::catalogoPos`.
- **Bug resuelto**: el catálogo para vender sin conexión solo guardaba 500 productos; ahora todos.
- **Bug resuelto**: escanear mientras se registraba el cobro metía el producto en la venta que se estaba cerrando y se perdía. Ahora avisa que lo escaneen otra vez.
- La búsqueda por nombre espera 180 ms sin teclear: antes un código de 13 dígitos hacía 13 consultas.
- **Botones de los más vendidos** (`MasVendidos.jsx`, `GET /api/productos/mas-vendidos` → `{ids}`): por número de ventas en 30 días, no por piezas; lo que no se puede escanear (sin código o a granel) pesa el triple. Precio y existencia salen del catálogo del equipo. Los ids se guardan en `localStorage` para vender sin conexión. En escritorio van debajo del resumen, en el espacio que sobra (decisión del dueño), y el resumen no debe cambiar de alto al agregar un producto: movería "Cobrar" y los botones bajo el dedo. En celular, una fila bajo el buscador.
- **Buscador**: ↑ ↓ eligen el resultado y Enter lo agrega (sin flechas, el primero; con un código numérico incompleto y varios resultados pide elegir). `3*` antes de buscar, escanear o tocar un botón agrega 3; a granel acepta fracción (`1.25*jamon`). Lógica en `leerMultiplo` y `renglonDeEnter` (`utils/catalogoPos.js`).
- Todo lo que agregue un producto en el POS pasa por `intentarAgregar(producto, cuantas)`: valida existencias, fracciones y que no haya un cobro en curso. No llamar `addItem` directo.
- Desplegar el backend antes que el frontend.
- Test: `tests/Feature/CatalogoPosTest.php`.

## Sonido al escanear y cobro sin conexión (2026-12-26)
- **Sonido**: un bip al agregar y dos tonos graves si el código no existe, no hay existencias o no se pudo agregar (`beep` / `beepError` en `utils/scannerBeep.js`). Solo al escanear, no con los botones. Se apaga con la bocina del POS (`localStorage` `pos-sonido`, por equipo). En el POS la cámara se abre con `sonido={false}`: suena el resultado, no la lectura.
- **Detectar la conexión** (`utils/conexion.js`): `navigator.onLine` sigue en true con el módem prendido y sin internet, y ahí los cobros fallaban. Ahora, si una petición no recibe respuesta (`sinRespuesta`: sin respuesta o 502/503/504), se pregunta al servidor con `HEAD /desktop-releases/version`, y cada 15 s hasta que conteste. No usar `navigator.onLine` directo.
- **Cobrar sin conexión** abre la misma ventana con cambio y ticket (folio "Pendiente"; el definitivo se asigna al registrarse). No factura ni manda WhatsApp. Imprime con navegador o USB directo; una impresora por servidor necesita conexión. La configuración del ticket se guarda en `localStorage` (`pos-config-ticket-{empresa}`). Lo vendido se descuenta del catálogo del equipo (`descontarVendido`).
- **No duplicar cobros**: el POS manda `clave` en `POST /api/ventas` y se guarda en `ventas.clave_local` (única por empresa). Si se repite, el servidor devuelve la venta ya registrada (200) sin mover caja ni existencias. Un cobro espera 15 s; si no hay respuesta se guarda en el equipo y se manda después con la MISMA clave. No generar otra al reintentar.
- Las ventas guardadas se registran solas al volver la conexión o al abrir la app. Si el servidor rechaza una (sin existencias, caja cerrada) se queda guardada, con el motivo y el botón "Registrar ahora".
- **Límite**: una venta guardada toma la fecha y la caja del momento en que se registra, no del cobro. Hay que dejar que se registren antes de cerrar caja.
- Migración `2026_12_26_000002`: desplegar el backend antes que el frontend.
- Test: `VentaLibreTest::test_reenviar_el_mismo_cobro_no_lo_registra_doble`.

## Abonos de clientes y la caja (2026-12-26)
- **Bug resuelto**: un abono en efectivo no subía lo que debía haber en la caja y al cerrar salía como sobrante. Ahora `abonos.caja_id` dice a qué turno entró y `CajaDineroService::resumenCaja()` lo suma (`abonos_clientes` en `GET /caja/actual` y en el detalle del turno). No crea un movimiento de caja: el corte lo sumaría dos veces.
- `POST /abonos` acepta `caja_id`: id = entró a esa caja abierta; `null` = no entró a la caja (`fuera_de_caja`). Si no viene (apps de Windows anteriores) usa la caja abierta de quien registra o, si no tiene, la única abierta de la sucursal; con varias no adivina. También guarda `user_id`, quién lo recibió. Los abonos anteriores no tienen caja ni usuario.
- `GET /api/abonos/cajas` (`gestionar abonos`): cajas abiertas, con `sugerida`. La regla para elegir caja es la misma que en pagos a proveedores y vive en `CajaDineroService` (`cajaSugerida`, `opciones`).
- **Bug resuelto**: el corte sumaba al efectivo todos los abonos, también tarjeta y transferencia. Ahora solo efectivo que no sea `fuera_de_caja` (cambia el total de cortes pasados que tenían esos abonos). En el corte por periodo `pagos_clientes` es solo lo de la caja y `pagos_clientes_otros` lo demás. En el del día, `pagos_clientes` es todo y `dinero_caja.pagos_clientes` lo de la caja.
- Test: `tests/Feature/AbonoCajaTest.php`.

## Cancelar una venta a crédito baja la deuda (2026-12-26)
- **Bug resuelto**: `VentaController@cancelar` no tocaba `clientes.saldo_credito` y el cliente seguía debiendo una venta cancelada. Ahora `deudaPorQuitar()` resta lo que quedó a crédito.
- Si el cliente ya abonó, aunque sea en parte, responde 422 y pide usar "Devolver productos", que baja lo que falta y regresa el resto. Se considera abonada si la venta tiene abonos propios o si el cliente debe menos que esa venta (los abonos de la pantalla son al cliente, sin `venta_id`). Se revisa antes de cancelar el CFDI.
- La venta se bloquea al cancelar: dos clics no regresan dos veces existencias ni deuda.
- Las deudas que no cuadren por ventas canceladas antes de este arreglo salen en `php artisan cuentas:revisar`.
- Test: `DevolucionTest`.

## Revisión nocturna de cuentas (2026-12-26)
- `php artisan cuentas:revisar` (solo lee, nunca corrige) compara lo guardado contra lo que lo originó: deuda de clientes, pagos de cada venta, totales de caja, existencias contra kardex, ventas canceladas y sus facturas. Lógica en `RevisionCuentasService`. Reemplaza a `clientes:revisar-deudas`.
- Corre a las 3:00 am (hora del negocio) con `--avisar`: guarda el resultado en `superadmin_config` y manda correo a los superadmins solo por lo nuevo. Se ve en superadmin → Revisión (`GET /api/superadmin/revision-cuentas`; `POST` revisa al momento sin guardar ni avisar).
- **Un total nuevo que se guarde en la BD necesita su comparación en `RevisionCuentasService`.**
- `tests/TestCase.php` hace esta revisión al terminar CADA test: si una operación deja algo sin cuadrar, el test falla. `$cuentasCuadran = false` solo si el test inventa datos a mano, nunca para tapar una falla.
- `scripts/test-mysql.sh` corre todos los tests en MySQL, en bases aparte (`ventas_pruebas_N`) con un usuario que no puede tocar otras. SQLite no revisa tipos de columna: correrlo antes de subir cambios de BD.
- **Bug resuelto**: `ventas.cfdi_status` era un enum con solo `timbrado` y `cancelado`, y MySQL rechazaba `en_proceso`, `cancellation_requested` y `error`: la factura se hacía o se cancelaba en el PAC y la venta no se podía actualizar. Ahora es texto (migración `2026_12_26_000004`). No usar enum para estados.
- Test: `tests/Feature/RevisionCuentasTest.php`.

## Submódulos por negocio (2026-12-26)
- El superadmin prende o apaga por negocio también Inventario, Marcas, Promociones y Reparto de dinero. Antes iban pegados a otro módulo y no se podían quitar solos.
- `Empresa::SUBMODULOS` (submódulo => módulo del que depende). Vienen prendidos: solo se apagan con una fila `activo = false` en `empresa_modulos`, así que uno nuevo no necesita migración. Apagar el módulo apaga sus submódulos. Los planes no los tocan (`MODULOS_POR_EMPRESA`).
- Para saber qué tiene un negocio usar `modulosActivos()` / `tieneModulo()`, no leer `empresa_modulos` directo: ahí no están los submódulos que nadie ha tocado.
- **Una pantalla nueva del menú lleva su propia clave**: `SUBMODULOS` + `MODULOS_POR_EMPRESA`, rutas con `module:clave` y, en el frontend, `Sidebar`, `App.jsx`, `Roles.jsx` y `GRUPOS_MODULOS`. No reutilizar la clave de otra pantalla.
- Promociones apagadas: `GET /promociones/pos` responde `[]` y el POS deja de aplicarlas, también en las apps de Windows ya instaladas (ahí el menú las sigue mostrando hasta actualizar, pero el servidor las rechaza).
- Inventario apagado no quita agregar existencias desde el POS, los negados ni el historial de un producto. Marcas apagadas: no se crean ni editan, pero leerlas sigue permitido y los productos conservan la suya.
- Test: `tests/Feature/SubmodulosTest.php`.

## Pedidos: teléfono y anticipo (2026-12-27)
- `pedidos.telefono_cliente`: se copia del cliente o de la cotización y es el que usan los envíos por WhatsApp si no se escribe otro.
- Tabla `pedido_pagos` = lo que el cliente ha dejado a cuenta. Una devolución es un renglón en negativo; no se guarda ningún total: `Pedido::montoPagado()` lo suma y las respuestas traen `pagado` y `pagos`.
- `POST /pedidos` acepta `anticipo: {monto, metodo_pago, caja_id?}`. Después: `POST /pedidos/{id}/pagos {monto, metodo_pago, caja_id?, devolver?}`. Cajas para elegir: `GET /pedidos/cajas`. Todo con `gestionar pedidos`.
- El efectivo entra o sale de la caja igual que un abono (`caja_id`: id | null = no pasó por la caja | ausente = la sugerida). La regla vive en `CajaDineroService::cajaDeEfectivo()`, compartida con abonos. `resumenCaja()` trae `anticipos_pedidos`. En los cortes, `pagos_clientes` = abonos + anticipos.
- No se cobra más que el total, no se edita el pedido por debajo de lo pagado y no se elimina si tiene dinero del cliente. Cancelar sí se permite: el dinero se queda hasta usar "Devolver".
- **Un pedido es venta hasta que se entrega** (ver "Pedidos: entregar, Listo y lista por fecha"). Mientras tanto no descuenta existencias ni sale en reportes. No cobrarlo además en el POS: contaría doble.
- **Bugs resueltos**: el buscador de pedidos no filtraba (la pantalla manda `search` y el servidor leía `q`); un pedido de días pasados no se podía editar, y después de las 6 pm la fecha salía de mañana.
- Test: `tests/Feature/PedidoAnticipoTest.php`.

## Pedidos: entregar, Listo y lista por fecha (2026-12-27)
- **Entregar registra la venta** (`POST /pedidos/{id}/entregar`, `PedidoEntregaService`): cuenta en ventas, reportes y meta ese día, baja existencias (solo renglones con `producto_id`) y da puntos. Exige estar pagado completo; `pago` cobra lo que falta en el mismo paso. Sin existencias no cobra ni entrega.
- El dinero ya entró a la caja al cobrarlo en el pedido. Por eso esa venta va con `caja_id = null` y método `anticipo` (`ventas.tipo_pago`, `pagos.metodo`). **Todo total por método de pago debe incluir `anticipo` en su propio renglón** (`pedidos` en cortes, `por_pago.anticipo` en reportes) y nunca sumarlo a efectivo o tarjeta.
- `pedidos.venta_id` liga los dos. Con venta, el pedido no cambia de estado ni recibe pagos. Cancelar la venta regresa el pedido a `listo` con su dinero; "Devolver productos" funciona como en cualquier venta. Factura: forma de pago con la que más se cobró (`Venta::metodoPrincipal()`).
- `sin_venta: true` = ya se cobró en el POS: solo cambia el estado, y solo si el pedido no tiene dinero. Elegir `entregado` como estado (apps de Windows anteriores) hace lo mismo si no hay dinero; si lo hay, registra la venta. Los pedidos entregados antes no cambiaron.
- `PartidasVentaService` prepara y guarda partidas para el POS y los pedidos: un cambio en cómo se vende un producto va ahí.
- Estado nuevo `listo`. Los estados viven en `Pedido::ESTADOS` y `pages/pedidos/estados.js`. `pedidos.status`, `ventas.tipo_pago` y `pagos.metodo` ya son texto, no enum.
- WhatsApp: al crear sale "Pedido confirmado", al marcar Listo "está listo para recoger" con lo que resta. Al entregar no se manda nada.
- `GET /pedidos?vista=por_entregar|hoy|manana|atrasados|todos` ordena por fecha de entrega y trae `conteos`. Sin `vista` (apps anteriores), lo más reciente.
- **Bug resuelto**: los renglones "Del catálogo" de pedidos y cotizaciones perdían su producto (zod quitaba `producto_id`). Los guardados antes son renglones libres: no bajan existencias.
- **Bug resuelto**: `validate()` reordena los renglones cuando solo algunos traen `producto_id`; por eso se usa `ksort` antes de guardarlos.
- **Bug resuelto**: el descuento general se mostraba menor en el detalle, el correo y el PDF del pedido (`subtotal` ya lo trae restado). Usar `Pedido::desglose()`.
- Test: `tests/Feature/PedidoEntregaTest.php`.
