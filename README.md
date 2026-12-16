# Cobro Ya — cobros con CoDi® para WooCommerce y Shopify

[![CI](https://github.com/AlexiMarin/cobro-ya/actions/workflows/ci.yml/badge.svg)](https://github.com/AlexiMarin/cobro-ya/actions/workflows/ci.yml)

Cobra con **CoDi®** en tu tienda en línea, sin comisión por transacción, usando la [API de pey](https://docs.pey.mx).
El dinero llega directo a la **cuenta bancaria** del comercio.

▶️ **[Video (2:20)](https://youtu.be/MfRFIAAJiyE)** ·
🛒 **[Tienda demo WooCommerce](https://hackaton-wordpress.aleximarin.com/)** ·
🛍️ **[Tienda demo Shopify](https://cobro-ya-demo.myshopify.com/)** (contraseña en la entrega) ·
⬇️ **[Descargar plugin](../../releases/latest)**

> Proyecto para el **Hackatón México 2026**. Participa en el **Bounty de WordPress** y en el **Bounty de Shopify** de pey.
> Stack de los bounties: **AWS CDK · AWS Lambda (Python 3.12) · API Gateway · DynamoDB**.

## Entregables por bounty

Cada bounty tiene su propio entregable, que se instala y se usa por separado. Los dos se apoyan en el mismo backend.

| | Bounty de WordPress | Bounty de Shopify |
|---|---|---|
| **Entregable** | Plugin de WordPress, con o sin WooCommerce | App de Shopify con extensión del checkout |
| **Código** | [`plugin/cobro-ya`](plugin/cobro-ya) | [`shopify`](shopify) + [`shopify.py`](backend/src/cobro_ya/shopify.py) y [`handlers/shopify.py`](backend/src/cobro_ya/handlers/shopify.py) |
| **Cobros con CoDi®** | QR, solicitud al celular y página de pago de pey | QR y página de pago de pey, en la página de Gracias |
| **Al recibir el pago** | El pedido pasa a Procesando | La orden se marca como pagada |
| **Si nadie paga** | El pedido se cancela solo | La orden se cancela sola y el inventario regresa |
| **También incluye** | Anticipos, pago dividido, guía de reembolso, shortcode `[cobro_ya]`, detalle del pago en el pedido y página de transacciones | Página de configuración del comercio y etiquetas para pagos tardíos o dobles |
| **Demo** | [Tienda](https://hackaton-wordpress.aleximarin.com/) y [donación](https://hackaton-wordpress.aleximarin.com/donacion/) | [Tienda](https://cobro-ya-demo.myshopify.com/) (contraseña en la entrega) |
| **Instalación** | [ZIP del plugin](../../releases/latest) · [pasos](#instalar-en-woocommerce) | [Pasos](#instalar-en-shopify) |

**Compartido por los dos:** el [backend](backend) y su [infraestructura](infra), este README y la [guía de adopción](ADOPCION.md).

| Tecnología que piden los bounties | Dónde está |
|---|---|
| AWS CDK | [`infra`](infra): toda la infraestructura de AWS se despliega con `make deploy` |
| Lambda en Python + API Gateway | [`backend/src/cobro_ya/handlers`](backend/src/cobro_ya/handlers) |
| DynamoDB | [`backend/src/cobro_ya/store.py`](backend/src/cobro_ya/store.py) |

El plugin se instala en WordPress con un ZIP, y la extensión se publica con Shopify CLI, porque corren en esas plataformas
y no en AWS.

## Cuánto ahorra el comercio

Lo que cobraría una tarjeta por el mismo pedido, con una tarifa de referencia de **3.6% + $3 MXN, más IVA**:

| Pedido | Comisión con tarjeta | Comisión por transacción con CoDi® | Ahorro |
|---:|---:|---:|---:|
| $200 | $11.83 | $0 | **$11.83** |
| $500 | $24.36 | $0 | **$24.36** |
| $1,000 | $45.24 | $0 | **$45.24** |
| $2,500 | $107.88 | $0 | **$107.88** |

Una tienda con **100 pedidos de $500 al mes se ahorra $2,436 al mes**. Cálculo: `(monto × 3.6% + $3) × 1.16`. La tarifa
exacta depende del procesador de cada comercio.

## Por qué le sirve a pey

- **Un solo backend para todas las tiendas.** pey lo despliega una vez; los comercios solo instalan el plugin o la app.
- **Ningún recurso de AWS por tienda.** Una sola llave KMS (atada a cada comercio por el contexto de cifrado) y una
  sola tabla. Una tienda sin ventas casi no cuesta.
- **Cada instalación es un comercio nuevo** cobrando con CoDi a través de pey.

| Tiendas | Pagos al mes | Costo AWS al mes (us-east-1) |
|---:|---:|---:|
| 1,000 | 10,000 | ~US$2.76 |
| 10,000 | 100,000 | ~US$8.83 |
| 10,000 | 1,000,000 | ~US$58.91 |
| 50,000 | 5,000,000 | ~US$286 |

Estimación sin capa gratuita. El mismo volumen con un recurso por tienda (una llave KMS y un secreto cada una)
costaría ~US$1,490 al mes.

### Costo por cada 1,000 cobros pagados

| Servicio de AWS (US$) | 10,000 cobros al mes | 100,000 cobros al mes | 1,000,000 de cobros al mes |
|---|---:|---:|---:|
| DynamoDB | 0.022 | 0.022 | 0.021 |
| Lambda | 0.020 | 0.019 | 0.015 |
| KMS | 0.104 | 0.014 | 0.004 |
| API Gateway | 0.008 | 0.008 | 0.006 |
| SQS | 0.027 | 0.004 | 0.002 |
| Logs, alarmas y trazas | 0.093 | 0.020 | 0.010 |
| Transferencia y scheduler | 0.002 | 0.002 | 0.001 |
| **Total por cada 1,000 cobros** | **~US$0.28** | **~US$0.09** | **~US$0.06** |

Mismo modelo que la tabla anterior (1,000 tiendas en la primera columna y 10,000 en las otras dos). Incluye los QR que
se abandonan: 1.5 cobros creados por cada uno pagado. Las sumas pueden variar por redondeo.

Tres decisiones mantienen bajo ese costo:

- **Cero scans.** Cada lectura de DynamoDB va por llave o por índice, así que no se encarece cuando crece la tabla.
- **TTL.** Los registros se borran solos: cobros a los 90 días, webhooks procesados a los 7 y llaves de idempotencia a
  los 2. El historial completo vive en pey.
- **Conciliación central.** Una sola tarea cada 5 minutos revisa los cobros vencidos de todas las tiendas, con un índice
  que solo contiene los pendientes. No hay un cron por tienda.

### Comparación con otros diseños

| Diseño | Con 1,000 tiendas | ¿pey lo puede operar como servicio? |
|---|---|:---:|
| Un despliegue del backend por tienda | 1,000 backends que actualizar y vigilar | ❌ |
| Un secreto de Secrets Manager por tienda | ~US$400 al mes solo en secretos | ✅ |
| Una llave KMS y un secreto de Secrets Manager por tienda | ~US$1,400 al mes solo en llaves y secretos | ✅ |
| **Cobro Ya**: una llave KMS con contexto de cifrado por comercio | **~US$2.76 al mes en total** | ✅ |

**[Guía para pey: adoptarlo en un día →](ADOPCION.md)** Despliegue en la cuenta de pey, dominio propio para que la
URL del webhook nunca cambie, alarmas, cómo se suma un comercio, costos, límites y qué se transfiere.

## Probado en producción

Pagos reales con CoDi® desde la app de un banco, con API keys de producción de pey (pey no tiene sandbox). Datos del
backend; los ids de transacción van recortados.

| Fecha (CDMX) | Tienda | Método | Monto | Resultado | Transacción |
|---|---|---|---:|---|---|
| 9 dic 2026, 18:19 | API directa, sin tienda | QR | $1.00 | Pagado; registrado por el webhook de pey | `01M9EN…XYXR` |
| 9 dic 2026, 19:05 | WooCommerce | QR | $1.00 | Pagado; aviso firmado entregado a WordPress | `01M9ER…0X2Q` |
| 10 dic 2026, 14:08 | Shopify | QR | $1.00 | Pagado; pedido marcado como pagado en Shopify | `01M9GS…DYMP` |
| 14 dic 2026, 21:38 | Shopify | QR | $0.01 | Pagado; pedido marcado como pagado en Shopify | `01M9VW…3KFZ` |
| 14 dic 2026, 22:58 | WordPress (shortcode, sin pedido de WooCommerce) | QR | $0.01 | Pagado; aviso firmado entregado a WordPress | `01M9W1…BJ0C` |
| 15 dic 2026, 00:52 | WordPress (shortcode, sin pedido de WooCommerce) | Página de pago de pey, desde el celular | $0.01 | Pagado; aviso firmado entregado a WordPress | `01M9W7…DFVK` |
| 15 dic 2026, 01:02 | WooCommerce | Solicitud al celular | $0.01 | Pagado; aviso firmado entregado a WordPress | `01M9W8…S4BG` |
| 15 dic 2026, 17:03 | WooCommerce | QR | $0.01 | Pagado; aviso firmado entregado a WordPress | `01M9XZ…BPMY` |
| 15 dic 2026, 17:10 | WooCommerce | Solicitud al celular | $0.01 | Pagado; aviso firmado entregado a WordPress | `01M9XZ…D1MJ` |
| 15 dic 2026, 17:12 | Shopify | QR | $0.01 | Pagado; pedido marcado como pagado en Shopify | `01M9XZ…NVGZ` |
| 15 dic 2026, 17:14 | WordPress (shortcode, sin pedido de WooCommerce) | QR | $0.01 | Pagado; aviso firmado entregado a WordPress | `01M9XZ…ZSNF` |
| 15 dic 2026, 17:15 | WordPress (shortcode, sin pedido de WooCommerce) | QR | $0.01 | Pagado; aviso firmado entregado a WordPress | `01M9XZ…QZ80` |
| 15 dic 2026, 21:20 | WooCommerce | QR | $0.01 | Pagado; confirmado con pey antes de registrarlo | `01M9YD…9Z2E` |
| 15 dic 2026, 21:27 | WooCommerce | QR, anticipo | $0.02 | Pagado; pedido en espera del resto | `01M9YE…BEFR` |
| 15 dic 2026, 21:28 | WooCommerce | QR, resto del anticipo | $0.03 | Pagado; pedido completo | `01M9YE…18FS` |
| 15 dic 2026, 21:33 | WooCommerce | QR, pago dividido (1 de 2) | $0.03 | Pagado; pedido en espera de la otra parte | `01M9YE…23TD` |
| 15 dic 2026, 21:33 | WooCommerce | QR, pago dividido (2 de 2) | $0.03 | Pagado; pedido completo | `01M9YE…CZ8T` |

También se probaron los cobros que vencen sin pago: en WooCommerce el pedido se canceló solo unos 10 minutos después de
vencer el cobro (15 dic 2026, 01:24), y en Shopify el pedido se canceló solo y el inventario regresó (10 dic 2026, 14:05).

## Cómo se ve el pago

**WooCommerce**

1. En el checkout el cliente elige CoDi® y la forma de pagar: **código QR**, **solicitud de pago a su celular** o
   **página de pago de pey**.
2. Al confirmar, la página del pedido muestra el QR (o espera la solicitud en el celular) con una cuenta regresiva.
   Mientras no se pague, la página dice "Completa tu pago" y no muestra el pedido como recibido.
3. El cliente paga desde la app de su banco. pey avisa al backend con un webhook, el backend avisa a WordPress con una
   notificación firmada y el pedido pasa a **Procesando**. La página se actualiza sola.
4. Si la solicitud al celular no llega, el cliente puede cambiar a un QR para el mismo pedido.
5. Si se acaba el tiempo, el cliente puede generar un código nuevo. Si nadie paga, el pedido se cancela unos 10
   minutos después, tras confirmar con pey que no hubo pago, y el inventario regresa.

**WooCommerce: anticipo y pago dividido**

El comercio los activa en WooCommerce → Ajustes → Pagos → Cobro Ya. El cliente los elige en la página del QR, en
**Otras formas de pagar**, antes de pagar.

| Opción | Cómo funciona | Total mínimo | Producto para probarla |
|---|---|---:|---|
| **Anticipo** | Paga ahora el porcentaje que define el comercio y el resto después, desde un enlace | $0.02 | [Taza para probar anticipo](https://hackaton-wordpress.aleximarin.com/product/taza-para-probar-anticipo/) |
| **Pago dividido** | El cliente escribe entre cuántas personas (2 a 50), cada una con su enlace y su QR | $0.01 por persona | [Taza para probar pago dividido](https://hackaton-wordpress.aleximarin.com/product/taza-para-probar-pago-dividido/) |

Con la taza de $0.01 no aparecen, porque un centavo no se puede dividir. Con el primer pago el pedido queda **En
espera** y, cuando se cubre el total, pasa a **Procesando**. Si nadie paga, se cancela solo; si ya hubo algún pago, el
comercio decide si espera el resto o lo devuelve.

| Elegir cómo pagar | Anticipo | Pago dividido |
|:---:|:---:|:---:|
| <img src="media/woocommerce-qr-dividido.png" width="260" alt="Página de pago con el QR y los botones para pagar un anticipo o dividir el pago"> | <img src="media/woocommerce-anticipo.png" width="340" alt="Anticipo pagado y resto del pago pendiente, con su enlace"> | <img src="media/woocommerce-pago-dividido.png" width="260" alt="Pago dividido entre dos personas, cada una con su enlace y un botón de WhatsApp"> |

**WordPress sin WooCommerce** ([ejemplo en vivo](https://hackaton-wordpress.aleximarin.com/donacion/))

1. En cualquier página se pone `[cobro_ya monto="150" concepto="Donación"]`: sirve para donaciones, cursos, citas o
   servicios.
2. El visitante toca **Pagar con CoDi®** y ve el QR con la cuenta regresiva, o **Pagar desde este celular** para abrir
   la página de pago de pey y regresar a la misma página.
3. La página confirma el pago sola y el comercio lo ve en **Pagos CoDi**. El monto va firmado: nadie lo puede cambiar
   desde el navegador.

**Shopify**

1. En el checkout el cliente elige **Pagar con CoDi®** (un método de pago manual).
2. En la página de Gracias y en la de Estado del pedido, la extensión de Cobro Ya muestra el QR con la cuenta
   regresiva. Quien compra desde el celular, y no puede escanear su propia pantalla, toca **Pagar desde este
   celular** y paga en la página de pago de pey por el mismo monto y con el mismo tiempo límite.
3. Al llegar el pago, el backend marca el pedido como pagado en Shopify (`orderMarkAsPaid`) y la página lo muestra.
4. Si no se paga a tiempo, el backend cancela el pedido con `orderCancel`, regresa el inventario y avisa al cliente.

## Cómo lo ve el comercio

En las capturas se taparon los códigos QR, los correos, las CLABE, las claves de rastreo y parte de los ids.

**El pago en el pedido y el reembolso guiado.** Cada pedido muestra su estado, sus transacciones de pey y quién ya pagó.
Como pey todavía no tiene API de reembolsos, el plugin muestra los datos para hacer el SPEI de regreso y registra el
reembolso en WooCommerce. El plugin no mueve dinero.

| Pago en el pedido | Reembolso guiado |
|:---:|:---:|
| <img src="media/woocommerce-pedido-pagado.png" width="280" alt="Detalle de un pago dividido, ya pagado, en el pedido de WooCommerce"> | <img src="media/woocommerce-reembolso.png" width="277" alt="Datos para reembolsar por SPEI y formulario para registrar el reembolso"> |

**Transacciones CoDi:** los cobros de la API key del comercio, con su pedido o pago.

<img src="media/woocommerce-transacciones.png" width="800" alt="Lista de transacciones CoDi con fecha, monto, estado, método y pedido">

<details>
<summary><b>Más capturas:</b> página de anticipo, pagos del shortcode y ajustes</summary>

**QR con opción de anticipo**

<img src="media/woocommerce-qr-anticipo.png" width="320" alt="Página de pago con el QR y el botón para pagar un anticipo">

**Pagos CoDi** (shortcode, sin pedido de WooCommerce)

<img src="media/wordpress-pagos-codi.png" width="800" alt="Lista de pagos hechos con el shortcode, pagados y vencidos">

**Ajustes del método de pago**

<img src="media/woocommerce-ajustes.png" width="800" alt="Ajustes de Cobro Ya en WooCommerce: título, descripción, métodos y minutos para pagar">

</details>

## Arquitectura

Cobro Ya tiene tres partes:

| Parte | Carpeta | Qué hace |
|---|---|---|
| Plugin de WordPress | [`plugin/cobro-ya`](plugin/cobro-ya) | Método de pago CoDi para WooCommerce (checkout clásico y de bloques) y shortcode `[cobro_ya]` para cualquier página |
| App de Shopify | [`shopify`](shopify) | Método de pago manual + extensión que muestra el QR en la página de Gracias |
| Backend | [`backend`](backend) + [`infra`](infra) | AWS Lambda (Python) + API Gateway + DynamoDB, desplegado con AWS CDK |

Las dos tiendas usan el mismo backend. Cada comercio conecta **su propia API key de pey**; el backend la guarda
cifrada con KMS y no se guarda en WordPress. El dinero nunca pasa por Cobro Ya: llega directo a la cuenta del comercio.

```
          WooCommerce (plugin PHP)            Shopify (extensión del checkout)
                    │  token por tienda                │  session token de Shopify
                    ▼                                  ▼
             ┌──────────────── API Gateway (HTTP API) ────────────────┐
             │  /v1/*  ApiFunction        /shopify/*  ShopifyFunction │
             │  /v1/webhooks/{merchantId}  WebhookFunction  ◄──────── pey (webhooks firmados)
             └───────────────┬──────────────────────────┬─────────────┘
                             ▼                          ▼
                 DynamoDB (una tabla, KMS)     SQS → NotifyFunction ──► WordPress /notify (firmado)
                             ▲                                       └─► Shopify Admin GraphQL
                             │
          EventBridge Scheduler (cada 5 min) → ReconcileFunction ──► pey (consulta cobros vencidos)
```

- **ApiFunction** (`/v1/*`): registra comercios, crea cobros (QR, push o link de pago) y consulta su estado. Cada
  petición del plugin se autentica con el token de la tienda.
- **WebhookFunction** (`/v1/webhooks/{merchantId}`): recibe los webhooks de pey (`codi.qr.payment_received`,
  `codi.pn.payment_received`, cambios del link de pago), verifica la firma con el secreto `whsec_…` de ese comercio
  ([Standard Webhooks](https://www.standardwebhooks.com/)) y registra el pago una sola vez aunque el webhook llegue
  repetido.
- **NotifyFunction** (SQS): avisa a la tienda. A WordPress le manda una notificación firmada; en Shopify marca el
  pedido como pagado o lo cancela. Reintenta con backoff y, si se agotan los reintentos, el mensaje queda en una cola de
  mensajes fallidos con alarma.
- **ReconcileFunction** (cada 5 minutos): red de seguridad por si un webhook no llega. Después de que vence un cobro, le
  pregunta a pey si hubo pago; si no lo hubo, lo da por vencido y avisa a la tienda para cancelar el pedido.
- **ShopifyFunction** (`/shopify/*`): instalación de la app (OAuth con tokens que expiran), página de configuración
  del comercio, QR del pedido para la extensión y webhooks obligatorios de Shopify.
- **DynamoDB**: una tabla (`pk`/`sk` + un índice) para comercios, tiendas de Shopify, cobros, pagos e idempotencia.
  Cifrada con una llave KMS propia, con recuperación a un punto en el tiempo y TTL para limpiar registros viejos.
- **Secretos**: la API key de pey y el secreto del webhook de cada comercio se cifran con KMS (atados al comercio por
  el contexto de cifrado). El client secret de la app de Shopify vive en SSM Parameter Store.

El backend solo usa la biblioteca estándar de Python y `boto3`. No guarda datos personales del comprador: solo ids de
pedido, montos y estados (el teléfono se manda a pey para la solicitud de pago y no se guarda).

### Cómo se usa la API de pey

| Endpoint de pey | Para qué |
|---|---|
| `POST /codi/qr` | Crear el QR del pedido |
| `POST /codi/pn` | Mandar la solicitud de pago al celular del cliente |
| `POST /payment-link/create` | Página de pago de pey (CoDi y, si el comercio los activó, tarjetas, Apple Pay y Google Pay) |
| `GET /transaction/api-key` | Validar la API key al conectar la tienda y listar los cobros del comercio |
| Webhooks de pago | Confirmar el pago en segundos (lo que recomienda pey, en vez de consultar) |
| `GET /transaction/{id}` | Confirmar con pey cada pago de WordPress que avisa el webhook, antes de registrarlo |
| `GET /transaction/codi/qr/{id}`, `GET /transaction/{id}`, `GET /payment-link/{id}` | Conciliar cobros vencidos cuyo webhook no llegó |

### Instalación en minutos

Se instala en minutos: zip en WordPress u OAuth en Shopify, cada tienda conecta su propia llave de pey (validada y
guardada cifrada) y una lista de pasos la guía hasta quedar lista para cobrar.

**Shopify:** se instala con OAuth (tokens que expiran, permisos mínimos `read_orders`/`write_orders` y webhooks de
privacidad de Shopify).

## Seguridad y confiabilidad

- **El dinero nunca pasa por Cobro Ya:** llega directo a la cuenta del comercio.
- La API key de pey y el secreto del webhook **se guardan cifrados con KMS en el backend**, no en WordPress.
- **Cada pago se aplica una sola vez**, aunque el webhook llegue repetido.
- **Ningún aviso se pierde:** la notificación a la tienda pasa por SQS con reintentos y cola de mensajes fallidos con alarma.
- **Doble confirmación en WordPress:** además de verificar la firma del webhook, el backend le pregunta a pey por la
  transacción antes de registrar el pago. Si pey no la confirma, no se registra y se pide el reintento.
- **Conciliación cada 5 minutos** con pey por si un webhook no llega.
- **Protección contra SSRF:** el backend solo llama a URLs públicas por HTTPS.
- **Pago doble (QR y link del mismo pedido):** el pedido se marca pagado una vez y el segundo pago se etiqueta para devolverlo.
- **Pedidos vencidos:** se cancelan solos y el inventario regresa.
- **No se guardan datos personales** del comprador.
- **91 pruebas** (backend con moto y aserciones de CDK) + lint de Python y PHP en CI.

### Firmas

| Comunicación | Cómo se verifica |
|---|---|
| pey → backend | Firma [Standard Webhooks](https://www.standardwebhooks.com/) (HMAC-SHA256) con el secreto de cada comercio; se rechaza si tiene más de 5 minutos |
| Backend → WordPress | HMAC-SHA256 sobre la fecha y el cuerpo del aviso; se rechaza si tiene más de 5 minutos |
| WordPress → backend | Token propio de cada tienda por HTTPS; el backend solo guarda su hash |
| Extensión de Shopify → backend | Session token firmado por Shopify (JWT HS256) |
| Shopify → backend | HMAC-SHA256 en la instalación y en los webhooks |

### Idempotencia

- **Al crear el cobro:** cada intento lleva una llave de idempotencia. Si la petición se repite, el backend regresa el
  cobro que ya existe en vez de crear otro.
- **Al recibir el pago:** se descartan los webhooks repetidos por su id, y cada transacción de pey se registra una sola
  vez, aunque la reporten el webhook y la conciliación.

### Límite de intentos

| Qué se limita | Límite |
|---|---|
| Peticiones a la API | 50 por segundo, con ráfagas de 100 |
| Registro de comercios (`POST /v1/merchants`) | 2 por segundo, con ráfagas de 5 |
| Pagos nuevos con el shortcode | 60 por hora por IP (ajustable con un filtro de WordPress) |
| Consultas a pey que fallan | 3 intentos con espera entre ellos |
| Avisos a la tienda | 10 entregas con espera creciente; después, cola de mensajes fallidos con alarma |

### Qué pasa si se cae pey

- **Al crear un cobro:** el cliente ve un error y puede volver a intentarlo. La llave de idempotencia se libera para que
  el reintento funcione.
- **Con un cobro ya creado:** si el webhook no llega, la conciliación le pregunta a pey después del vencimiento. Si pey
  no responde, vuelve a intentarlo unos 5 minutos después.
- **No se cancela a ciegas:** Cobro Ya solo da por vencido un cobro cuando pey responde que no hubo pago.
- **Al conectar una tienda:** si pey no puede validar la API key, no se guarda y se pide reintentar.

## Requisitos

- Cuenta de AWS y AWS CLI con un perfil configurado.
- Node.js (para la CLI de AWS CDK, que se corre con `npx`) y [uv](https://docs.astral.sh/uv/) para Python 3.12.
- Composer (solo para el lint de PHP).
- Una API key de pey en producción por cada tienda (pey no tiene sandbox: los cobros de prueba son reales, de $1 MXN).
- Para Shopify: cuenta en el [Dev Dashboard](https://dev.shopify.com/dashboard/) y [Shopify CLI](https://shopify.dev/docs/api/shopify-cli).

## Desplegar el backend

```bash
cp config.local.mk.example config.local.mk   # PROFILE, STAGE y, opcional, ALARM_EMAIL y API_DOMAIN
make install
make test
make deploy
```

`make deploy` crea dos stacks: **Data** (tabla de DynamoDB y llave KMS) y **Api** (funciones, API Gateway, colas,
scheduler y alarmas). La región está en [`cdk.json`](cdk.json). La salida `ApiUrl` es la URL del backend.

- **Dominio propio (opcional)**: `make help-domain` explica los dos pasos (zona de Route 53 y luego certificado).
- **Alarmas (opcional)**: con `ALARM_EMAIL` llegan por correo los errores 5xx, los errores de las funciones y los
  mensajes que no se pudieron entregar.

## Instalar en WooCommerce

1. Descarga `cobro-ya.zip` del [último release](../../releases/latest) del repo.
2. En WordPress → **Plugins → Añadir nuevo → Subir plugin**, sube el zip y actívalo.
3. En **Ajustes → Cobro Ya**, pega tu API key de pey y da clic en **Conectar**.
4. Copia la URL de webhook que aparece, configúrala en tu API key en [portal.pey.mx](https://portal.pey.mx) y pega
   aquí el secreto del webhook (`whsec_…`).
5. Activa CoDi en WooCommerce → Ajustes → Pagos. La moneda de la tienda debe ser MXN.

Para generar el zip desde el código: `make plugin-zip` (queda en `dist/cobro-ya.zip`). Más detalles en
[`plugin/cobro-ya/readme.txt`](plugin/cobro-ya/readme.txt).

## Instalar en Shopify

### Como app publicada (flujo del comercio)

Así sería para un comercio una vez que la app esté en la Shopify App Store:

1. Instala **Cobro Ya** desde la App Store y acepta los permisos (`read_orders`, `write_orders`).
2. Se abre la página de configuración de Cobro Ya:
   1. Pega tu **API key de pey**.
   2. En [portal.pey.mx](https://portal.pey.mx) → Webhooks, pega la URL que te muestra la página y copia aquí el
      secreto (`whsec_…`).
   3. Elige el **tiempo para pagar** (10 a 60 minutos).
3. En Shopify → Configuración → Pagos → **Métodos de pago manuales**, crea uno llamado **Pagar con CoDi®** (el nombre
   debe incluir «CoDi»).
4. En Configuración → **Checkout** → **Editar**, agrega el bloque **Cobro Ya** en las páginas de **Gracias** y de
   **Estado del pedido**.

El comercio no despliega nada: usa el backend que opera quien publica la app.

### En una tienda de desarrollo (para probarla hoy)

La app todavía no está en la App Store, así que para probarla se publica desde el
[Dev Dashboard](https://dev.shopify.com/dashboard/) y se instala en una tienda de desarrollo:

1. Despliega el backend (`make deploy`).
2. En el Dev Dashboard crea una app y pon su **client ID** en `config.local.mk` (`SHOPIFY_API_KEY`), junto con
   `API_URL` (la salida `ApiUrl` de `make deploy`).
3. `make shopify-secret` guarda el client secret en SSM Parameter Store, y `make deploy` agrega las rutas `/shopify/*`.
4. En el Dev Dashboard → tu app → Settings → **Access requests**, activa **Network access** y en **Protected customer
   data** selecciona **Level 1** con el motivo *App functionality*.
5. `make shopify-deploy` publica una versión de la app y de su extensión.
6. Crea una tienda de desarrollo en MXN, instala la app desde el Dev Dashboard y sigue los pasos del comercio de
   arriba (desde el paso 2).

Detalles en [`shopify/README.md`](shopify/README.md).

pey permite un webhook por API key, así que cada tienda (WordPress o Shopify) usa su propia API key.

## Desarrollo

| Comando | Qué hace |
|---|---|
| `make test` | Tests del backend y de la infraestructura (pytest, con moto para DynamoDB, KMS y SQS) |
| `make lint` | Ruff para Python y PHP_CodeSniffer (WordPress Coding Standards) para el plugin |
| `make synth` / `make diff` | Revisa la plantilla de CloudFormation o los cambios antes de desplegar |
| `make deploy` | Despliega el backend |
| `make plugin-zip` | Empaqueta el plugin de WordPress |
| `make shopify-deploy` | Publica una versión nueva de la app de Shopify |

### Estructura

```
backend/src/cobro_ya/
  handlers/       api.py, webhook.py, notify.py, reconcile.py, shopify.py (una Lambda cada uno)
  charges.py      crear cobros, registrar pagos y decidir el estado
  merchants.py    registro de comercios y sus credenciales
  pey.py          cliente de la API de pey (reintentos e idempotencia)
  shopify.py      OAuth, firmas y Admin GraphQL de Shopify
  store.py        acceso a DynamoDB
  crypto.py       cifrado con KMS
  signing.py      firmas HMAC entre el backend y WordPress
backend/tests/    tests del backend
infra/stacks/     data_stack.py y api_stack.py (CDK)
plugin/cobro-ya/  plugin de WordPress
shopify/          app de Shopify y su checkout UI extension
```

## Limitaciones conocidas

- **Reembolsos**: el dinero se devuelve a mano, por SPEI desde el banco, porque pey todavía no tiene API de reembolsos.
  En WooCommerce el plugin muestra los datos y registra el reembolso.
- **Shopify**: los métodos de pago manuales no pueden cobrar dentro del checkout, así que el QR aparece en la página
  de Gracias, con el pedido ya creado y su pago pendiente. Shopify tampoco deja cambiar sus textos de "pedido
  confirmado". Aun así, el pedido no se queda abierto: si no se paga en el tiempo elegido, Cobro Ya lo cancela
  automáticamente en el panel de Shopify, regresa el inventario y le avisa al cliente.
- **Pago doble en Shopify**: si alguien paga el QR y también la página de pago de pey, el pedido queda pagado y se
  etiqueta `cobro-ya-pago-doble` para que el comercio reembolse uno de los dos pagos.
- **Moneda**: solo MXN, porque CoDi solo cobra en pesos.
