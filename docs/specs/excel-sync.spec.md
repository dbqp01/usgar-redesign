# Spec: Sincronización con la hoja de planificación («Excel como BD»)

**Estado:** activo en producción desde 2026-12-10 (cron cada 10 min: apply + espejo WEB + pared PLANING; `EXCEL_SYNC_ENABLED=1`)
**Código:** `app/Features/Panel/` (import/apply/mirror), `cron/excel-sync.php` (apply + espejo WEB) y `scripts/excel-import-dryrun.php` (solo dev)
**Docs relacionadas:** [`PMS.md`](../PMS.md) §D · [`ARCHITECTURE.md`](../ARCHITECTURE.md) · [`ROADMAP.md`](../ROADMAP.md)

## Propósito

El dueño opera el hotel en una hoja de Google (`Planing Usgar San Pedro 2025.xlsx`).
Esta spec define cómo esa hoja se sincroniza con MySQL/QloApps **sin** convertirla
en una segunda fuente de verdad y sin riesgo de sobreventa.

## Contexto verificado (2026-12-09, sobre una copia de prueba)

- La hoja tiene **una sola pestaña** (`Hoja1`): una pared de ocupación con
  **21 filas de habitación** (101–107, 201–207, 301–303, KILLA, CHASKA, INTY, Dto 211)
  y **679 columnas de fecha** (2025-01-01 → 2026-11-10).
- Las 2.282 celdas con texto son **notas libres**, no registros: mezclan huésped,
  agencia, número de personas, precio, medio de pago, `PAID`, `(R)`, `CHECK IN`,
  `LIMPIEZA`, `ARREGLAR CERRADURA`, `OCUPADA`, `NO SHOW`, `SOBRE VENTA`.
  Hay más de 40 colores de relleno sin semántica uniforme.
- **Conclusión:** la pared de ocupación no es importable con fiabilidad. Se lee,
  nunca se aplica automáticamente.

## Fuente de verdad

- **Inventario y reservas transaccionales:** MySQL + QloApps. Única autoridad.
- **Excel:** superficie de planificación del dueño. Se importa **solo** desde una
  pestaña con contrato estricto (`IMPORT`, una fila = una reserva) y se le
  devuelve un espejo de lo reservado por la web (`WEB`).
- Toda reserva manual que consuma inventario **debe** terminar en QloApps
  (vía `PmsPortInterface`), o el Channel Manager no la verá y las OTAs pueden
  sobrevender. Este es el punto crítico de la integración.

## Requisitos funcionales (EARS)

- **RF-01** La pestaña `IMPORT` DEBE tener exactamente estas columnas:
  `reservation_id`, `room_code`, `checkin`, `checkout`, `guest_name`, `guests`,
  `channel`, `status`, `total_usd`, `paid`, `updated_at`, `notes`.
- **RF-02** CUANDO una fila tenga `room_code` desconocido, fechas inválidas,
  `checkout <= checkin`, estancia > 60 noches, `reservation_id` repetido o
  enums fuera de rango, EL SISTEMA DEBE rechazarla con número de línea y motivo,
  sin aplicar ninguna fila del lote.
- **RF-03** CUANDO dos reservas activas (`confirmed`/`pending`) de la misma
  habitación se solapen en `[checkin, checkout)`, EL SISTEMA DEBE marcar el
  conflicto y bloquear ambas hasta que el dueño lo resuelva en la hoja.
- **RF-04** EL SISTEMA DEBE aplicar cada reserva por `reservation_id` de forma
  idempotente y solo si `updated_at` es más reciente que el guardado.
- **RF-05** CUANDO una reserva exista en BD y no en la hoja, EL SISTEMA DEBE
  avisar y **no borrarla** (las cancelaciones se expresan con `status=cancelled`).
- **RF-06** EL SISTEMA DEBE producir primero un reporte dry-run
  (crear/actualizar/cancelar/rechazar) y no aplicar nada sin una ejecución
  explícita.
- **RF-07** CUANDO se aplique una reserva confirmada, EL SISTEMA DEBE consumir
  inventario en QloApps: `paid=1` crea una orden pagada; `paid=0` deja un hold
  a la espera de pago; ambos bloquean la habitacion fisica. Si QloApps falla,
  DEBE dejar la fila en estado reintentable y reportarlo.
- **RF-12** CUANDO una reserva ya tenga orden en QloApps, EL SISTEMA NO DEBE
  editarla ni cancelarla: DEBE marcarla `manual` para que el dueno actue en el
  back-office (no se tocan tablas `qlo_*` de ordenes).
- **RF-13** CUANDO se cancele un hold sin orden, EL SISTEMA DEBE marcarlo y
  dejar que el cron existente libere la reserva del webservice.
- **RF-08** CUANDO se cree una reserva web/OTA, EL SISTEMA DEBE agregarla a la
  pestaña `WEB`; un fallo de la hoja NUNCA debe bloquear la reserva.
- **RF-09** EL SISTEMA NUNCA DEBE escribir en `Hoja1` ni en ninguna pestaña que
  no gestione él mismo (`WEB` y `PLANING`).
- **RF-10** La sincronización DEBE estar apagada por defecto
  (`EXCEL_SYNC_ENABLED=0`) y poder detenerse sin desplegar código.
- **RF-11** SIEMPRE las credenciales de Google DEBEN vivir en variables de
  entorno; ninguna clave, ID de hoja ni dato de huésped va al repositorio.
- **RF-14** CUANDO exista una reserva pagada en QloApps no creada por el sitio
  ni por el apply, EL SISTEMA DEBE incluirla en `WEB` con su canal, sin
  duplicar las reservas del sitio.
- **RF-15** EL SISTEMA DEBE mantener una pestaña `PLANING` con el mismo
  lenguaje visual que la `Hoja1` del dueño (habitaciones en filas, días en
  columnas, reserva como banda de color por canal), reescrita entera en cada
  corrida sobre una ventana de 60 días desde hoy; es de solo lectura para las
  personas y nunca alimenta el apply.

## Requisitos no funcionales

- **Seguridad:** cuenta de servicio con scope `spreadsheets`; la hoja se comparte
  con esa cuenta (Editor para poder escribir `WEB`). La clave privada se guarda
  en variables de entorno de Hostinger, nunca en `dist/`.
- **Resiliencia:** la importación es un job CLI/cron, no un endpoint público.
- **Trazabilidad:** cada aplicación registra lote, filas aplicadas, rechazadas y
  errores de QloApps.

## Contratos

| Columna | Tipo | Regla |
|---|---|---|
| `reservation_id` | texto | `[A-Za-z0-9_-]{3,40}`, único |
| `room_code` | texto | código físico: `101`…`107`, `201`…`207`, `301`…`303`, `KILLA`, `CHASKA`, `INTY`, `211` |
| `checkin` / `checkout` | fecha | `YYYY-MM-DD`, `checkout > checkin`, ≤ 60 noches |
| `guest_name` | texto | no vacío |
| `guests` | entero | 1–10 |
| `channel` | enum | `web`, `booking`, `expedia`, `direct`, `walkin`, `other` |
| `status` | enum | `confirmed`, `pending`, `cancelled` |
| `total_usd` | decimal | ≥ 0, opcional |
| `paid` | 0/1 | — |
| `updated_at` | fecha-hora | `YYYY-MM-DD HH:MM:SS`, last-write-wins |
| `notes` | texto | libre |

Variables de entorno: `GOOGLE_SA_KEY_FILE` (JSON local) o
`GOOGLE_SA_EMAIL` + `GOOGLE_SA_PRIVATE_KEY` (PEM en una linea), `GOOGLE_SHEET_ID`,
`EXCEL_SYNC_ENABLED`, `CURL_CA_BUNDLE` (solo dev/Windows).

## Apply (v1)

`php cron/excel-sync.php --google --apply` (exige `EXCEL_SYNC_ENABLED=1`; sin
`--rooms` usa `EXCEL_ROOM_CODES`). Ledger propio `sheet_reservations` (se
autocrea) con `reservation_id` como clave idempotente y los ids `qlo_cart_id` /
`qlo_order_id`.

- Crea el cart en QloApps, registra el hold local que `confirmOrder` exige y,
  si `paid=1`, crea la orden pagada con modulo `excel`.
- Precio: `total_usd × getExchangeRatePEN()` (la tasa del PMS); la orden vive
  en PEN como las del sitio.
- La habitacion fisica se resuelve por `qlo_htl_room_information.room_num`; si
  no existe, la fila se bloquea (no se adivina).
- El guest de QloApps usa un alias deterministico
  `reservas+<reservation_id>@<dominio-de-DEFAULT_REPLY_EMAIL>`.
- Si la orden ya existe, editar fechas/habitacion o cancelar es `manual`.
- `notes` y el desglose de precio por noche no se envian a QloApps; `total_usd`
  es el total de la estadia.
- Limite: el apply no cruza la disponibilidad fisica contra reservas web/OTA ya
  existentes en QloApps. El espejo `WEB` (abajo) reduce el riesgo, pero la hoja
  debe reflejar lo que el dueno conozca y el calendario se revisa antes de
  aplicar.

## Espejo WEB (v1.1)

El mismo cron, despues del apply, reescribe la pestana `WEB` con **dos
fuentes**, una fila por habitacion:

1. **Reservas del sitio**: `provisional_bookings` (status `paid` y estancia no
   terminada) con `reservation_id` (`WEB-{cart_id}`, sufijo `-1`, `-2` en
   multi-habitacion), `room_type`, `channel=web`, `status=confirmed`,
   `total_usd`, `paid=1` y `updated_at` (fecha de creacion); `notes` vacio.
2. **Reservas que viven solo en QloApps**: ordenes en un estado pagado
   (`qlo_order_state.paid=1`) con `booking_detail` activo y salida >= hoy, una
   fila por linea de reserva. `reservation_id=PMS-{id_order}-{id_detail}`,
   `room_type` = nombre del producto, `channel` segun `qlo_orders.module` y
   `payment` (`booking`, `expedia`, `direct` para altas manuales del
   back-office, `other` para el resto), `status=confirmed`, `paid=1`,
   `total_usd = total_paid_amount / conversion_rate` y `notes` = habitacion
   fisica + referencia + canal crudo cuando no se reconoce. Se excluyen las
   ordenes creadas por el sitio (`source USGAR-*`, modulos
   `mercadopago`/`excel`): ya llegan por la fuente 1, y las aplicadas desde la
   hoja ya estan en `IMPORT`.

Si la pestana `WEB` no existe la crea el mismo cron (`ensureSheet`). Limpia
`WEB!A2:L` y reescribe entero: idempotente y sin duplicados. Nunca toca
`IMPORT` ni `Hoja1`. Si la API de Google o el PMS fallan, el cron lo reporta y
no reescribe la hoja (no publica un espejo incompleto); la reserva web nunca se
ve afectada (fail-soft, RF-08).

Limites: una reserva OTA «pago en hotel» que QloApps registre como pendiente no
aparece hasta que su orden pase a pagada; el total se aproxima con la moneda y
la tasa que grabo la orden. Las reservas OTA reales existiran recien cuando el
Channel Manager este activo (`docs/PMS.md` §D).

## Pared de planificación PLANING (v1.2)

Para que el dueño lea la hoja como su `Hoja1` y no como una tabla plana, el
cron genera una pestaña `PLANING` con `SheetPlaningMirror`:

- **Filas:** las habitaciones físicas de QloApps (`listRooms`:
  `qlo_htl_room_information`, orden natural) con etiqueta `101 · Doble`.
- **Columnas:** 60 días desde hoy, cabecera `jue 10 dic`; la primera columna
  (`ROOMS`) queda congelada junto con la cabecera.
- **Celdas:** cada reserva pagada (incluidas las del sitio, vía
  `listActiveBookings($today, includeSiteOrders: true)`, porque necesita la
  habitación física) escribe `huésped xN · Canal` en su primera noche y pinta
  la banda de color sobre todas sus noches; el día de checkout no ocupa noche.
  Las estancias que cruzan la ventana se recortan a ella.
- **Colores por canal** (pastel, como la Hoja1): web azul claro, booking azul,
  expedia ámbar, directo lila, OTA rojo suave.
- **Idempotencia:** cada corrida limpia y reescribe la pestaña entera y
  reaplica los formatos (`batchUpdate`: grilla blanca con bordes, cabecera y
  columna `ROOMS` en gris, anchos de columna). Un fallo del PMS o de la API no
  deja una pared a medias: se reporta y no se publica.
- `Hoja1` sigue intacta: el sistema no la lee ni la modifica (RF-09).

## Verificación

- Implementado `app/Features/Panel/Domain/ReservationSheetImport.php` (validación
  y diff puros, sin BD) + CLI `scripts/excel-import-dryrun.php`.
- `tests/Unit/Features/Panel/ReservationSheetImportTest.php`: 11 tests / 29
  aserciones OK (fila válida, habitación desconocida, fechas invertidas, ID
  repetido, solape bloquea ambas, `updated_at` nuevo/viejo, cancelación,
  cancelada sin registro previo, fila ausente no se borra, `paid=0`).
- PHPStan nivel 7 sobre la clase: sin errores.
- CLI sobre un libro con 8 filas: 3 aceptadas, 4 errores (habitación inexistente,
  fechas invertidas, ID repetido, solape) y acciones create solo para las válidas.
- Comandos:
  `php scripts/excel-import-dryrun.php hoja.xlsx --rooms=101,...,211`
  (exit 0 sin errores, 2 con errores) · PHPUnit focalizado · PHPStan.
- Apply: `SheetReservationApplier` + `SheetReservationRepository` +
  `SheetReservationApplierTest` (10 tests con PMS y ledger falsos): alta pagada
  crea hold+orden, `paid=0` queda en hold, habitacion desconocida bloquea sin
  PMS, reserva aplicada no se edita, cancelar hold lo libera, cancelar orden es
  manual, pago posterior confirma el hold, cambio de fechas es manual, fallback
  local del PMS bloquea, flag apagado lanza. Total focalizado: 29 tests.
- **No ejecutado contra MySQL ni QloApps reales**: el apply se probo solo con
  fakes. La primera corrida real requiere un entorno/destino de pruebas
  autorizado y revisar el reporte antes de encenderlo en produccion.
- 2026-12-09: se valido en la hoja REAL la fila `TEST-SYNC-1` (create, 0
  errores) y se retiro de `IMPORT`; la hoja quedo en 0 filas.
- **Staging local 2026-12-09** (MariaDB 11 en Docker + webservice QloApps
  simulado, sin tocar produccion): `TEST-PAID` creo la orden pagada con
  `total_paid=350 PEN` (100 USD × 3.5), `current_state=2`, `module=excel`,
  habitacion fisica 11 y su pago; `TEST-HOLD` quedo en hold. Segunda corrida:
  0 acciones. Cancelar el hold lo libero (provisional `failed`); cancelar la
  orden pagada quedo `manual` sin tocar `qlo_*`; pagar el hold despues creo la
  orden 2 reutilizando el cart 778 (280 PEN); mover las fechas de una orden
  aplicada quedo `manual` y no altero la orden. Repetir cada corrida: 0 acciones.
- El staging valida SQL, ledger, idempotencia y flujo PMS, pero **no** una
  instancia QloApps real.
- **Producción 2026-12-09** (autorizado: «Probar ahora»; MySQL externo abierto
  temporalmente y retirado al terminar): `TEST-PROD-1` (room 101, `2027-01-10→12`,
  `paid=0`, 50 USD) creó el hold real en QloApps — orden/cart 1, habitación
  física 102 (el webservice asigna la primera libre del tipo), `provisional_bookings`
  pending y ledger `held` con `qlo_cart_id=1`; el sitio pasó a 11/12 Dobles y el
  calendario reflejó el bloqueo. Cancelar la fila en la hoja → apply
  `cancelled` → `cron/cleanup.php` liberó la reserva (`is_cancelled/refunded=1`)
  y el sitio volvió a 12/12. Re-ejecutar el apply: 0 acciones (idempotente).
  Filas de prueba borradas del ledger y de `provisional_bookings`; la orden 1
  quedó «Cancelado» en QloApps (referencia `LLMRGUZLW`).
- Hallazgos de esa corrida (corregidos/configurados): las 20 habitaciones
  estaban `id_status=2` (Inactive) y los 4 productos `show_at_front=0`, lo que
  impedía crear cualquier reserva (no solo las de Excel); el lookup de
  `PS_OS_CANCELED` fallaba con filas globales NULL (la orden del hold quedaba
  «awaiting payment»); y `/api/rooms/calendar` contaba doble un hold activo
  (`booking_detail` + `provisional_bookings`) — los dos últimos corregidos en
  el repo, pendientes de deploy.
- Verificación local: 49 tests focalizados (adapter SQL, manual blocks, disable
  dates, import, applier) · PHPStan nivel 7 sobre el adapter: sin errores.
- Extremo a extremo verificado el 2026-12-09 sobre la copia nativa
  `USGAR TEST IA - Planing (copia)`: cuenta de servicio con Editor, escritura de
  6 filas en `IMPORT` y lectura del mismo rango por `--google` (4 aceptadas,
  2 rechazadas, 1 aviso).
- **Producción 2026-12-10 (activación completa)**: clave JSON de la cuenta de
  servicio subida a `hbuilds/config/` (fuera de `public_html`) y
  `GOOGLE_SA_KEY_FILE`, `GOOGLE_SHEET_ID`, `EXCEL_ROOM_CODES` y
  `EXCEL_SYNC_ENABLED=1` guardados en hPanel (efecto inmediato). Cron de
  Hostinger `*/10 * * * *`:
  `/usr/bin/php /home/u941268346/domains/usgarhoteles.com/public_html/cron/excel-sync.php --google --apply`.
  Primera ejecución real (17:51): `Filas: 0`, `Errores: 0`, `Aplicadas: 0`,
  `Espejo WEB: 0 reservas`; la pestaña `WEB` quedó creada con la cabecera de 12
  columnas. `/api/health` (`healthy`, BD online) y `/api/rooms` sin cambios.
- **Espejo PMS (2026-12-10, desplegado)**: `QloAppAdapter::listActiveBookings`
  (órdenes en estado pagado, una fila por `qlo_htl_booking_detail`, excluye
  `source USGAR-*`) + `SheetPmsMirror` (canal, habitación física y total
  convertido a USD). Tests `SheetPmsMirrorTest` (5 casos).
  **No verificado contra QloApps real**: no hay reservas OTA ni altas manuales
  que leer hasta activar el Channel Manager; la primera corrida real debe
  revisarse antes de confiar en la pestaña.
- **Hoja real convertida el 2026-12-09**: existe un Google Sheet nativo
  `Planing Usgar San Pedro 2025` (sin el badge `.xlsx`) con `Hoja1` intacta y la
  pestaña `IMPORT` (solo cabecera). La cuenta de servicio, el dueño original y
  los 3 editores tienen Editor; el `.xlsx` original queda como respaldo. El
  dry-run contra la hoja real devuelve 0 filas y exit 0.
- Riesgo operativo: al convertir se crea un archivo NUEVO (propiedad de quien
  convierte) y **no hereda sharing**; el equipo debe usar el enlace nuevo y no
  seguir editando el `.xlsx`. Transferir la propiedad al dueño es un paso
  manual pendiente (Share → Editor → Transferir propiedad).
- **Pared PLANING (2026-12-10)**: `SheetPlaningMirror` (builder puro +
  requests de formato) + `listRooms`/`includeSiteOrders` en el puerto PMS y el
  adapter. Tests `SheetPlaningMirrorTest` (5 casos: cabecera, texto solo en la
  primera noche, recorte a la ventana, habitación desconocida, formatos) y
  `QloAppAdapterSqlTest` (2 casos nuevos). Focalizado: 29 tests / 116
  aserciones OK; PHPStan nivel 7 sin errores.
- **Producción 2026-12-10 (pared PLANING)**: deploy `c9c7ad1` completado
  18:48:56; corrida real del cron 18:53:46 →
  `Espejo WEB: 0 web + 0 PMS.` / `Planificación: 20 habitaciones x 60 días.`
  La pestaña `PLANING` existe con la cabecera congelada, la columna `ROOMS`
  en gris, los 20 `room_num` reales (sin `211`) y las columnas de fecha
  (`jue 10 dic` …); el `batchUpdate` de formatos se aplicó sin error.

## Puesta en marcha (runbook)

1. En Google Cloud: crear proyecto (o usar uno existente), habilitar
   **Google Sheets API** y crear una **cuenta de servicio** sin roles de
   proyecto (el acceso se da en la hoja, no en IAM).
2. Crear una clave JSON para la cuenta y guardarla **fuera del repositorio**.
   En local: `GOOGLE_SA_KEY_FILE=C:/ruta/segura/sa.json`. En Hostinger:
   `GOOGLE_SA_EMAIL` + `GOOGLE_SA_PRIVATE_KEY` (PEM en una línea, base64 o con
   `\n` escapados).
3. La hoja debe ser un **Google Sheet nativo**: la API rechaza documentos
   Office (`.xlsx`). Usar Archivo → Guardar como Hojas de cálculo de Google y
   compartir ESA copia con la cuenta de servicio como Editor. Al convertir, los
   permisos no se heredan: hay que volver a compartir.
4. Crear la pestaña `IMPORT` (no tocar `Hoja1`) y cargar la cabecera de 12
   columnas. La pestaña `WEB` la crea el cron al primer apply. La `Hoja1` puede
   quedarse como está.
5. Configurar `GOOGLE_SHEET_ID`, `EXCEL_ROOM_CODES` (los 20 `room_num` reales)
   y correr el dry-run: `php scripts/excel-import-dryrun.php --google`.
6. Encender `EXCEL_SYNC_ENABLED=1` y programar en Hostinger (cada 10 min):
   `/usr/bin/php .../public_html/cron/excel-sync.php --google --apply`.
7. Windows/dev sin CA del sistema: `CURL_CA_BUNDLE=/ruta/cacert.pem`
   (nunca desactivar la verificación TLS).

La cuenta de servicio creada para las pruebas vive en un proyecto de Gemini del
dueño; para producción se recomienda un proyecto propio y rotar la clave.

## Desviaciones conocidas / TODO

- Cuenta de servicio con acceso de Editor a la hoja real y credenciales ya
  configuradas en Hostinger; falta transferir la propiedad del archivo nativo
  al dueño (paso manual de Google).
- El mapeo `room_code` → habitación física se resuelve por
  `qlo_htl_room_information.room_num` (no hace falta `RoomTypeRegistry`); el
  tipo de habitación sale de `id_product`. `211` se bloquea por no existir.
- Mientras una reserva manual no se aplique a QloApps, no bloquea OTAs.
- Espejo `WEB` (reservas web y PMS/OTA) y pared `PLANING` desplegados y
  activos el 2026-12-10: el cron crea las pestañas si faltan (`ensureSheet`);
  un fallo del espejo o de la pared no afecta al apply ni a la reserva.
- La pestaña `Hoja1` queda como está: el sistema no la parsea ni la modifica.
- En la pared, las reservas del sitio se etiquetan según su orden en QloApps
  (`module=mercadopago` → Web). Una reserva web anterior a ese módulo puede
  caer en `Directo`; se pinta igual, solo cambia la etiqueta.
