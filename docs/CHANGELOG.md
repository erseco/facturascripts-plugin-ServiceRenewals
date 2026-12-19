# Changelog

Formato: [Keep a Changelog](https://keepachangelog.com/es-ES/1.1.0/).
FacturaScripts requiere versiones enteras o con un solo decimal, por lo que
la primera versión publicada es la `1.0` (etiqueta `1.0`).

## [1.7] - 2026-12-19

- Se guarda la empresa en cada suscripción para generar presupuestos y
  albaranes, detectar facturas y preparar los avisos de la empresa correcta.
- Las instalaciones con varias empresas deben asignar sus suscripciones
  anteriores desde la configuración. El cron omite las pendientes.
- El panel, las listas y las acciones reconocen la empresa activa cuando
  se utiliza MultiCompany 1.0. Los perfiles siguen siendo comunes.

## [1.6] - 2026-10-25

### Added

- Elegir el documento de renovación: presupuesto o albarán (#12). Se
  configura en los ajustes generales, en el perfil del producto y en la
  suscripción, con herencia. El albarán se adjunta al aviso igual que el
  presupuesto y, al facturarlo, la suscripción se renueva. Nuevo marcador
  `{{document_name}}`; si ya personalizaste el cuerpo del email, cámbialo tú
  si quieres que no diga «presupuesto».

### Changed

- Las herramientas de desarrollo (phpcs, php-cs-fixer y phpunit) se instalan
  fuera del `vendor` del núcleo (#10).

### Fixed

- Dejar vacío el «Precio particular» de una suscripción vuelve a usar el
  precio del producto: el campo vacío se guardaba como 0 y el presupuesto
  salía a 0 €. Lo mismo con los «Días de antelación» de la suscripción y del
  perfil, que dejaban de heredar (#11). Las suscripciones ya guardadas con 0
  hay que corregirlas vaciando el campo y guardando de nuevo.

## [1.5] - 2026-09-29

### Changed

- Subir `min_version` a 2025.7: el panel usa `Controller::view()` y la generación de presupuestos `Series::default()`, que no existen en 2025.

## [1.4] - 2026-09-22

### Added

- Añadir pruebas de vistas, acciones, cron, validación y reintentos de notificaciones con modelos reales.

### Changed

- Sustituir `DataBaseWhere` y `loadFromCode()` por las APIs actuales del núcleo, disponibles desde 2025.
- Medir toda la cobertura PHP, exigir un mínimo del 90 % y enviar los informes a Codecov desde CI.

## [1.3] - 2026-08-22

### Changed

- **Enviar aviso** reinicia también los avisos fallidos con los reintentos
  agotados (estado, contador y último error): tal cual, el worker descartaba
  el evento sin enviar nada y sin dejar rastro útil.
- **Enviar aviso** genera el presupuesto cuando el ciclo abierto todavía no
  tiene ninguno, en vez de limitarse a avisar de que no hay nada que enviar.
  Nunca abre el ciclo del periodo siguiente: eso sigue siendo trabajo del
  botón «Generar presupuesto». La lógica se mueve del controlador a
  `Lib/QuoteNotificationSender` para poder probarla.

### Fixed

- La generación del presupuesto de un ciclo queda serializada: bloqueo de
  fila (`FOR UPDATE`) y relectura de `quote_id` dentro de la transacción.
  Sin ello, dos procesos en paralelo (cron y «Enviar aviso», doble clic,
  peticiones simultáneas) podían crear cada uno su presupuesto para el mismo
  ciclo, dejando uno huérfano; ahora el perdedor de la carrera reutiliza el
  del ganador.
- El worker valida ahora que el archivo adjunto exista de verdad, no solo sus
  metadatos: si el PDF desaparece del disco se regenera antes de enviar, en
  lugar de salir el correo sin presupuesto aparentando estar todo en orden.
- «Enviar aviso» sobre un aviso fallido sin destinatario ya no lo deja a
  medias (pending, sin error registrado y sin evento en cola): se vuelve a
  resolver el email del cliente y, si sigue sin haber destinatario posible,
  el aviso conserva su estado fallido y el motivo.
- «Enviar aviso» ya no recurre al presupuesto de un ciclo anterior cuando la
  generación del presupuesto del ciclo abierto falla: el envío se aborta y el
  error queda registrado en el ciclo. Ante un fallo interno, mandar al cliente
  el presupuesto del periodo pasado es peor que no mandar nada.
- El worker ya no envía nunca un email de presupuesto sin adjunto: si falta el
  presupuesto o la exportación del PDF falla, `ensureQuoteAttachment()` aborta
  el envío con un error y la notificación queda como `failed` con reintentos,
  en vez de salir incompleta y marcarse como enviada.
- El PDF del presupuesto ya no se genera al pulsar **Enviar aviso**: lo
  construye el worker justo antes de enviar el correo, que es donde ya estaba
  previsto (`ensureQuoteAttachment`). Exportarlo es lo más caro del flujo y,
  hecho durante la petición, deja la interfaz bloqueada mientras dura; en el
  Playground, que ejecuta PHP en el navegador con WebAssembly, llega a
  congelar la pestaña.
- El adjunto del presupuesto se perdía en silencio cuando faltaba la carpeta
  `MyFiles/Cache`: la librería de PDF cachea ahí las métricas de las fuentes,
  `fopen()` devolvía `false` y el `fwrite()` siguiente lanzaba un `TypeError`
  que el plugin capturaba, dejando el aviso sin PDF. Ahora se asegura la
  carpeta antes de exportar. Reportado en la imagen base:
  erseco/alpine-facturascripts#24.
- `docker-compose.yml` publicaba `8080:8000`, pero el contenedor sirve en el
  8080: `http://localhost:8080` no llevaba a ninguna parte.
- El reenvío de un aviso ya enviado salía **sin el presupuesto adjunto**: al
  marcar el envío como correcto se borraban los archivos adjuntos pero no sus
  metadatos, así que `ensureQuoteAttachment()` consideraba que el PDF seguía
  ahí y no lo regeneraba, y el bucle de envío lo omitía en silencio al no
  existir el archivo. Ahora los metadatos se limpian junto con los archivos y
  cada reenvío reconstruye el PDF desde cero.
- El botón **Enviar aviso** de la ficha dejaba de funcionar en cuanto la
  suscripción se renovaba: buscaba el presupuesto en el ciclo abierto y, al
  pasar el ciclo a «renovado», avisaba de que no había nada que enviar. Ahora
  reenvía el del último ciclo que llegó a generarlo. Es el mismo fallo de
  `getOpenCycle()` que ya se corrigió en el listado, la ficha y el panel; esta
  acción se había quedado fuera.

## [1.2] - 2026-07-25

### Added

- Acceso a la factura de renovación desde la ficha de la suscripción: botón
  «Ver factura» junto a «Ver presupuesto», visible solo cuando la factura
  existe. Nuevo método `ServiceRenewal::getLastInvoice()`, espejo de
  `getLastQuote()`, y nueva clave de traducción `view-invoice` (el núcleo
  solo trae `view-estimation`).
- Textos de ayuda bajo los campos de la ficha de suscripción, del perfil de
  producto y de la configuración general, mediante el atributo
  `description` de las vistas. El de **fecha de vencimiento** avisa de que
  es la próxima, no la del último cobro, y de que una fecha pasada genera
  el presupuesto de inmediato.
- La renovación se aplica **en cuanto se emite la factura**, sin esperar a
  la siguiente pasada del cron. Nueva extensión del modelo `DocTransformation`
  del núcleo: al escribirse el vínculo presupuesto → factura se ejecuta la
  misma comprobación que hace el cron, sobre ese único ciclo
  (`RenewalProcessor::detectAndRenew()`). Respeta la política de cada
  suscripción, es idempotente y nunca interrumpe el guardado de la factura;
  el cron sigue siendo la red de seguridad.
- Estado de cobro de la factura en el listado y en el panel: **Emitida**,
  **Pagada** o **Vencida**, con color de fila y etiqueta propia. Sale de los
  campos `pagada` y `vencida` del núcleo.
- Nueva tarjeta del panel **Facturadas pendientes de renovar**: ciclos en
  estado `invoiced` o `renewal_pending`, es decir, aquellos con factura ya
  detectada cuya fecha de vencimiento todavía no ha avanzado.
- La tabla **Próximas renovaciones** del panel muestra el presupuesto y la
  factura del último ciclo, enlazados al documento del núcleo.
- Acceso al presupuesto desde la ficha de la suscripción: botón «Ver
  presupuesto» en la pestaña principal, que abre el presupuesto del ciclo
  abierto o, si ya se renovó, el del último ciclo que generó uno. Nuevo
  método `ServiceRenewal::getLastQuote()`.
- Columnas de presupuesto y factura enlazadas al documento del núcleo en la
  pestaña **Ciclos** de la suscripción y en el listado de renovaciones.

### Changed

- La línea del presupuesto de renovación ya no incluye el proveedor: se
  queda solo con el identificador del servicio y el periodo cubierto, que es
  lo que describe qué se renueva. El proveedor sigue disponible en la ficha
  de la suscripción, en el listado, en los filtros y en los avisos por email.
  Se elimina la clave de traducción `service-renewal-quote-provider`, que
  queda sin uso.
- Las columnas de presupuesto y factura de los listados dejan el valor a
  `null` cuando no hay documento (el núcleo ya muestra el guion), de forma
  que solo se enlazan las filas con documento real.

### Fixed

- El listado de suscripciones se quedaba sin presupuesto, sin factura y sin
  estado de ciclo justo después de renovar. Con la política `invoice`, el
  procesador detecta la factura y aplica la renovación en la misma pasada,
  dejando el ciclo en `renewed`; `RenewalListDecorator::decorateFull()` solo
  miraba `getOpenCycle()`, que excluye ese estado, y se quedaba sin ciclo del
  que leer los documentos. Ahora usa el ciclo abierto y, si no hay, el último.
- Los productos de la demo (`blueprint.json`) se creaban con control de
  stock, así que el presupuesto no llegaba a convertirse en factura: el
  núcleo revertía el documento con «No hay suficiente stock». Como son
  servicios, ahora se siembran con `nostock: true` y el flujo completo
  funciona sin tocar nada.
- El filtro **Facturados** del listado no encontraba las suscripciones ya
  renovadas: la subconsulta emparejaba el ciclo por
  `previous_expiration_date = expiration_date` y, al renovar, el vencimiento
  avanza y deja de coincidir. Ahora acepta también el ciclo cuyo
  `next_expiration_date` es el vencimiento actual, que es exactamente el que
  acaba de renovar.

## [1.1] - 2026-07-24

### Fixed

- Error al abrir la ficha de una suscripción (`EditServiceRenewal`): se
  llamaba al método inexistente `allWhereEq()` al cargar las notificaciones.
  Sustituido por la API correcta del núcleo `Model::all([Where::eq(...)])`.
  El mismo fallo afectaba a `RenewalScanner::findDue()` (procesamiento del
  cron) y a `RenewalFlowTest`. Reportado por analarama.
- Tests de flujo presupuesto → factura fallaban en CI con el aviso
  «No hay suficiente stock»: los productos de servicio de prueba se crean
  ahora con `nostock = true`. Trait `ServiceRenewalsFixtures` (inspirado
  en AiScan) centraliza clientes con `codpago`/`codserie` y productos de
  servicio sin stock, y expone el log del núcleo al fallar la transformación.

## [1.0] - 2026-07-21

### Added

- Perfiles de renovación por producto (`ServiceRenewalProfile`): periodicidad,
  antelación del presupuesto, días de recordatorio, generación y envío
  automáticos y política de renovación.
- Suscripciones por cliente (`ServiceRenewal`) con identificador del servicio,
  proveedor, fecha real de vencimiento y valores propios que sobrescriben el
  perfil.
- Ciclos de renovación (`ServiceRenewalCycle`) con historial completo:
  presupuesto, factura detectada, renovación aplicada y errores. Restricción
  única contra duplicados.
- Generación automática de presupuestos (`PresupuestoCliente`) con la línea
  del producto, el identificador del servicio y el periodo cubierto.
- Envío de presupuestos por email con PDF adjunto mediante la cola de
  trabajos y `NewMail`, con reintentos y registro de errores.
- Recordatorios configurables antes del vencimiento, sin duplicados.
- Detección de la transformación presupuesto → factura mediante
  `DocTransformation`, incluidas cadenas presupuesto → pedido → factura.
- Renovación automática al facturar o confirmación manual, con avance de
  fecha por meses naturales y recorte a fin de mes.
- Panel de resumen con tarjetas y próximas renovaciones.
- Listado con filtros por cliente, producto, tipo, proveedor, estado,
  vencimiento y estado del ciclo.
- Pestañas de renovaciones en las fichas de cliente y de producto.
- Pantalla de configuración global en Administración (plantillas de email,
  CC/BCC, reintentos, política predeterminada).
- Tests unitarios y de integración (fechas, ciclos, presupuestos,
  notificaciones, renovación, permisos).
- Entorno de desarrollo Docker con MariaDB, Mailpit y datos de demostración.
- Publicación automática en la forja de FacturaScripts desde GitHub Actions.

[Unreleased]: https://github.com/erseco/facturascripts-plugin-ServiceRenewals/compare/1.6...HEAD
[1.6]: https://github.com/erseco/facturascripts-plugin-ServiceRenewals/compare/1.5...1.6
[1.5]: https://github.com/erseco/facturascripts-plugin-ServiceRenewals/compare/1.4...1.5
[1.4]: https://github.com/erseco/facturascripts-plugin-ServiceRenewals/compare/1.3...1.4
[1.3]: https://github.com/erseco/facturascripts-plugin-ServiceRenewals/compare/1.2...1.3
[1.2]: https://github.com/erseco/facturascripts-plugin-ServiceRenewals/compare/1.1...1.2
[1.1]: https://github.com/erseco/facturascripts-plugin-ServiceRenewals/compare/1.0...1.1
[1.0]: https://github.com/erseco/facturascripts-plugin-ServiceRenewals/releases/tag/1.0
