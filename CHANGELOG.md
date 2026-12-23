# Cambios

Formato: [Keep a Changelog](https://keepachangelog.com/es/1.1.0/). Los cambios de
contrato de la API REST v1 se marcan con **[contrato]**: son aditivos salvo que se
indique lo contrario.

## Sin publicar

### Agregado
- **[contrato]** Antes de reenviar con la misma `Idempotency-Key` lo que quedó con recepción
  `0`/`5xx`, el API consulta la clave en Hacienda. El corte de red pudo darse después de que
  Hacienda lo recibió, y reenviarlo lo haría ver repetido. Si Hacienda ya la tiene, no reenvía:
  el documento queda con recepción `202` y el estado que Hacienda reporta, y responde `201` con
  `ya_recibido: true`. Si contesta que no la conoce, reenvía como antes; si el reenvío sale `400`
  y Hacienda ya muestra la clave, también queda recibido (`ya_recibido` y `reenviado: true`) en
  vez de rechazado. Si no se puede consultar, responde `502` con `sin_confirmar: true` y
  `Retry-After`, no reenvía y el documento no cambia.
- **[contrato]** Repetir `POST /documents` con la misma `Idempotency-Key` reintenta lo
  que Hacienda no recibió en vez de devolver el error para siempre: si la recepción
  respondió `0`/`5xx`, reenvía el **mismo XML firmado** (misma clave y consecutivo, token
  nuevo; responde `reenviado: true`); si falló antes de firmarse, lo vuelve a emitir con
  el mismo consecutivo (el intento fallido queda como historial sin la clave). Lo que
  Hacienda recibió (`202`) o rechazó (`400`) sigue siendo un replay que no la toca. Dos
  peticiones simultáneas con la misma clave → `409` (#55).
- `HACIENDA_CONNECT_TIMEOUT` (default `10` s): tiempo máximo para conectar con
  Hacienda en todas las llamadas (IdP, recepción, consulta y listado). Con Hacienda
  caída cada petición falla en segundos en vez de esperar `HACIENDA_TIMEOUT` (60 s) por
  llamada. El cliente del API debería esperar al menos 2 × `HACIENDA_TIMEOUT` (token +
  recepción) (#54).

### Corregido
- `TotalMedioPago` sale con los mismos decimales que se enviaron. Pasaba por flotante y con montos
  grandes cambiaba el último (`99999999999.99000` salía `99999999999.99001`), así que la suma de
  los medios de pago dejaba de dar el `TotalComprobante`.
- **[contrato]** El mensaje receptor (MR) se consulta en Hacienda como `{clave}-{consecutivo}`
  (la clave del comprobante recibido y el `NumeroConsecutivoReceptor` de 20 dígitos), que es
  como lo identifica la recepción. Con la clave sola Hacienda responde el estado de la factura
  del proveedor, que siempre tiene: `GET /documents/{id}/status` de un MR devolvía la aceptación
  de esa factura en vez de la del mensaje, y repetir `POST /documents` con la misma
  `Idempotency-Key` tras un `0`/`5xx` lo tomaba como `ya_recibido` sin haber enviado nunca el
  MR. Ahora el estado, `respuesta_mh_base64` y `ya_recibido` son los del mensaje; si Hacienda
  no lo tiene, el estado responde `404` y el reenvío lo manda.
- **[contrato]** `POST /documents` y `POST /documents/validate` exigen `informacion_referencia`
  en la FEC, como en NC, ND y REP. **No aditivo**: una FEC sin referencia pasa de `201` a `422`.
  El XSD 4.4 de la factura electrónica de compra la declara obligatoria, así que sin ella el
  XML no validaba y Hacienda la rechazaba. El endpoint legacy (`/api.php`) queda igual (#68).
- La FEE ya no escribe `ImpuestoNeto` en `LineaDetalle`: ese nodo no existe en el XSD 4.4 de
  exportación (después de `Impuesto` va `MontoTotalLinea`), así que toda FEE con una línea
  gravada salía con un XML inválido y Hacienda la rechazaba. Cambia la respuesta de `genXML`
  en `/api.php`: el fixture golden de la FEE se actualizó a propósito (#67).
- **[contrato]** `GET /documents/{id}/status` y `GET /hacienda/status` responden `404` cuando
  Hacienda no tiene la clave. Hacienda contesta a eso con `400` y `X-Error-Cause` «El
  comprobante [clave] no ha sido recibido.», no con `404`, y salía como `502`. Un `200` sin
  estado ya no se toma como «no la tiene»: sale `502`.
- `TotalMedioPago` sale con 5 decimales (era 2) en FE, NC, ND, TE, FEC y FEE, como ya salía en
  el REP. Es `DecimalDineroType` en el XSD, igual que `TotalComprobante`, y con dos o más medios
  de pago Hacienda rechaza el comprobante si su suma no coincide con el total (Anexos 4.4, nota
  de `TotalComprobante`). Recortado a 2 decimales, un total con IVA como `4499.98770` pagado en
  dos medios nunca cuadraba. Cambia la respuesta de `genXML` en `/api.php`: los fixtures golden
  de paridad se actualizaron a propósito.
- **[contrato]** `POST /documents` ya no responde `201` si Hacienda no recibió el
  comprobante. **No aditivo**: recepción `202` → `201`; `400` → `422` con `message` (la
  causa), `document_id`, `clave`, `estado: rechazado` y `recepcion`; sin conexión o
  `5xx` → `502` con `estado: error`: reintentar con el mismo `consecutivo` está
  permitido. El cuerpo es el mismo de siempre más `message`. El replay por
  `Idempotency-Key` sigue el mismo criterio (`200` en vez de `201`) (#53).
- **[contrato]** `GET /documents/{id}/status` ya no responde `200` cuando no hay estado:
  `502` si no se pudo consultar Hacienda (sin conexión, `5xx` u otro error, con la causa
  en `message`) y `404` si Hacienda no tiene la clave (`404` o cuerpo vacío). El estado
  guardado no cambia en esos casos. `GET /hacienda/status` usa el mismo criterio: un
  `5xx` de Hacienda ahora es `502`, no `404` (#52).
- **[contrato]** IdP de Hacienda caído (sin respuesta, `5xx` o `429`) → `503` con
  `Retry-After: 60` en `POST /documents`, `GET /documents/{id}/status`,
  `GET /hacienda/status` y `GET /comprobantes`; antes salía `422` y el cliente
  descartaba una emisión que iba a funcionar. Credenciales rechazadas por el IdP siguen
  en `422`. La emisión no consume consecutivo en ningún caso. `GET /documents/{id}/status`
  sin token ya no consulta Hacienda con token vacío: responde `422` (#51).
- **[contrato]** `GET /api/v1/catalogs/id-types` devuelve los códigos `01`–`06` de
  `Identificacion/Tipo` del XML v4.4 (`{codigo, descripcion}`) en vez de la tabla
  heredada (`fisico`, `juridico`…, sin `id`). **No aditivo**: quien usaba el `codigo`
  viejo recibe ahora el número. La emisión REST convierte los nombres heredados de la
  empresa y del receptor al código; `facturador/get_type_of_id` no cambia (#27).
- `HACIENDA_POLICY_URL` y `HACIENDA_POLICY_DIGEST` ahora cambian la política de firma
  XAdES (el firmador leía una clave de config inexistente). Sin definirlas se usa la
  política oficial v4.4, como hasta ahora (#26).

### Eliminado
- Variables `HACIENDA_ENV` y `LEGACY_OPEN_ENDPOINTS`: ningún código las leía. El
  ambiente sale de `environment` en la petición o de la empresa; las rutas legacy de
  facturación siguen abiertas como en el original (#26).

## Sin publicar — rama `audit/v4.4-2026-11`

### Corregido
- **[contrato]** `POST /api/v1/documents` ya no deja todo en `enviado`: el estado
  refleja la recepción de Hacienda (`202` → `enviado`, `400` → `rechazado` con la causa
  del header `X-Error-Cause`, `0`/`5xx` → `error`). La respuesta sigue siendo `201` con
  los mismos campos y agrega `estado` y `recepcion {status, causa}`; `documents` guarda
  `recepcion_status` y `mensaje_error` (#25).
- `GET /documents/{id}/status` guarda el `MensajeHacienda` (`respuesta-xml`) en
  `documents.respuesta_mh_base64`; `GET /documents/{id}` y `/status` devuelven además
  `xml_enviado_base64` y `respuesta_mh_base64` (respaldo fiscal descargable, Res. 0027 art. 7) (#25).
- `tipo: MR` por REST funciona: la clave es la del comprobante recibido, el consecutivo
  es el de la serie propia 05/06/07 según `mensaje`, y la recepción recibe `receptor` y
  `consecutivoReceptor` como `sendMensaje`. Campos nuevos del cuerpo: `clave`, `mensaje`,
  `detalle_mensaje`, `tipo_identificacion_emisor`, `numero_cedula_emisor`,
  `total_factura`, `monto_total_impuesto`, `codigo_actividad`, `condicion_impuesto`,
  `monto_total_impuesto_acreditar`, `monto_total_gasto_aplicable` (#24).
- El teléfono del emisor se omitía siempre (el generador comparaba el número contra
  8–20 en vez de su longitud; CRLibre #215, corregido upstream en #225). Mismo arreglo en
  `legacy/api/contrib/genXML/genXML.php`; se recapturaron las 7 golden afectadas, cuya
  única diferencia es el nodo `Telefono` del emisor.
- La fecha de la clave (posiciones 4–9) sale de `fecha_emision`, no del reloj del
  servidor; sin `fecha_emision`, el XML lleva la hora actual de Costa Rica.
- Dependencias con CVE: `laravel/framework` 12.70.2 (CVE-2026-114509 crítica,
  CVE-2026-114508, CVE-2026-102279), `guzzlehttp/guzzle` 7.16.1, `symfony/http-foundation`
  7.4.22 (ReDoS CVE-2026-108082), `symfony/yaml` 8.1.10, `symfony/mime` 7.4.22,
  `league/commonmark` 2.10.6, `league/flysystem` 3.36.0. `composer audit`: 0 avisos.

### Agregado
- **[contrato]** Header opcional `Idempotency-Key` (≤ 100 caracteres) en
  `POST /documents`: repetirlo devuelve `200` con el comprobante ya emitido
  (`idempotent_replay: true`) en vez de emitir otro. Un consecutivo que ya llegó a
  Hacienda responde `409` con `document_id`; uno que nunca llegó (error de firma, red,
  `400`) se puede reintentar.
- **[contrato]** `POST /api/v1/documents/validate`: mismo cuerpo que la emisión; genera,
  firma y valida contra el XSD oficial v4.4 sin consumir consecutivo ni enviar. Responde
  `{valid, errors, xml}`.
- `HACIENDA_XSD_BEFORE_SEND=true` valida el XML firmado antes de enviarlo (422 si no
  cumple). Apagado por defecto.
- Parámetros opcionales de la emisión: `situacion` (`normal`/`contingencia`/`sininternet`,
  por comprobante), `callback_url` (viaja como `callbackUrl` a Hacienda).
- `companies.proveedor_sistemas` (`PUT /company`): cédula del proveedor del sistema para
  `ProveedorSistemas`; vacío = la del emisor.
- Token del IdP de Hacienda en caché (TTL `expires_in − 30 s`, tope 270 s): una sola
  autenticación por ventana en vez de una por operación.
- Certificados `.p12` subidos cifrados en reposo con la `APP_KEY`
  (`stored_files.encrypted`); los existentes en claro siguen funcionando. El
  `download_code` pasa a ser aleatorio.
- `SANCTUM_EXPIRATION` (minutos de vida de los tokens; vacío = no expiran) y
  `AUTH_REGISTRATION_ENABLED` (apaga `POST /auth/register`).
- Imagen de producción publicada en GHCR por `.github/workflows/docker-publish.yml`;
  `docker-compose.prod.yml` acepta `API_IMAGE`.
- `openapi.json` exportado con `php artisan scramble:export`.
- Catálogo `medio_pago`: códigos `06` SINPE MOVIL y `07` Plataforma Digital (nota 6).

### Cambiado
- Orden de la emisión: credenciales, certificado y token se resuelven **antes** de
  consumir el consecutivo; cada intento queda registrado en `documents` desde que se
  reserva (estado `generando` → `enviado`/`rechazado`/`error`). Un fallo de firma o
  de XSD deja el intento en `error` con `mensaje_error` (antes no quedaba rastro).
- El código de seguridad de la clave es aleatorio cuando el cliente no lo manda
  (antes `00000000`).

### Migraciones
`2026_10_30_000001` … `000004`: columnas nuevas, todas nullable o con default; no tocan
datos existentes.
