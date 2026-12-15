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
| **También incluye** | Shortcode `[cobro_ya]`, detalle del pago en el pedido y página de transacciones | Página de configuración del comercio y etiquetas para pagos tardíos o dobles |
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

## Arquitectura

Cobro Ya tiene tres partes:

| Parte | Carpeta | Qué hace |
|---|---|---|
| Plugin de WordPress | [`plugin/cobro-ya`](plugin/cobro-ya) | Método de pago CoDi para WooCommerce (checkout clásico y de bloques) y shortcode `[cobro_ya]` para cualquier página |
| App de Shopify | [`shopify`](shopify) | Método de pago manual + extensión que muestra el QR en la página de Gracias |
| Backend | [`backend`](backend) + [`infra`](infra) | AWS Lambda (Python) + API Gateway + DynamoDB, desplegado con AWS CDK |

Las dos tiendas usan el mismo backend. Cada comercio conecta **su propia API key de pey**; el backend la guarda
cifrada con KMS y nunca llega al navegador ni a la base de datos de WordPress.

```
          WooCommerce (plugin PHP)            Shopify (extensión del checkout)
                    │  HMAC por tienda                 │  session token de Shopify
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
  petición del plugin va firmada con HMAC usando el token de la tienda.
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
| `GET /transaction/codi/qr/{id}`, `GET /transaction/{id}`, `GET /payment-link/{id}` | Solo para conciliar cobros vencidos cuyo webhook no llegó |

## Seguridad y confiabilidad

- La API key de pey y el secreto del webhook **nunca tocan WordPress ni el navegador**: se cifran con KMS en el backend.
- Cada petición de la tienda va **firmada con HMAC**; cada webhook de pey se verifica con **Standard Webhooks**.
- **Cada pago se aplica una sola vez**, aunque el webhook llegue repetido.
- **Ningún aviso se pierde:** la notificación a la tienda pasa por SQS con reintentos y cola de mensajes fallidos con alarma.
- **Conciliación cada 5 minutos** con pey por si un webhook no llega.
- **Protección contra SSRF:** el backend solo llama a URLs públicas por HTTPS.
- **Pago doble (QR y link del mismo pedido):** el pedido se marca pagado una vez y el segundo pago se etiqueta para devolverlo.
- **Pedidos vencidos:** se cancelan solos y el inventario regresa.
- **No se guardan datos personales** del comprador.
- **86 pruebas** (backend con moto y aserciones de CDK) + lint de Python y PHP en CI.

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

- **Reembolsos**: manuales, desde el banco o el portal de pey, porque pey todavía no tiene API de reembolsos.
- **Shopify**: los métodos de pago manuales no pueden cobrar dentro del checkout, así que el QR aparece en la página
  de Gracias, con el pedido ya creado y su pago pendiente. Shopify tampoco deja cambiar sus textos de "pedido
  confirmado". Aun así, el pedido no se queda abierto: si no se paga en el tiempo elegido, Cobro Ya lo cancela
  automáticamente en el panel de Shopify, regresa el inventario y le avisa al cliente.
- **Pago doble en Shopify**: si alguien paga el QR y también la página de pago de pey, el pedido queda pagado y se
  etiqueta `cobro-ya-pago-doble` para que el comercio reembolse uno de los dos pagos.
- **Moneda**: solo MXN, porque CoDi solo cobra en pesos.
