# Guía para pey: adoptar Cobro Ya en un día

Cobro Ya está hecho para que **pey lo opere como servicio**: pey despliega un solo backend en su cuenta de AWS y cada
comercio (WooCommerce o Shopify) se conecta solo, con su propia API key de pey. pey no hace nada por cada comercio
nuevo.

## Resumen

| | |
|---|---|
| Qué despliega pey | Un backend (2 stacks de AWS CDK) y, para Shopify, una app en el Dev Dashboard |
| Qué hace cada comercio | Instala el plugin o la app y pega su API key y el secreto del webhook |
| Recursos de AWS por comercio | Ninguno: cada comercio son unas filas en una tabla de DynamoDB |
| Costo | ~US$2.76 al mes con 1,000 tiendas y 10,000 pagos (tabla abajo) |
| Tiempo estimado | Medio día para el backend y el dominio; una hora para la app de Shopify |

## 1. Desplegar el backend en la cuenta de pey (≈1 hora)

Requisitos: AWS CLI con un perfil de la cuenta de pey, Node.js (para `npx aws-cdk`) y [uv](https://docs.astral.sh/uv/).

```bash
cp config.local.mk.example config.local.mk
# PROFILE=<perfil de pey>  STAGE=prod  ALARM_EMAIL=<correo de guardia>  API_DOMAIN=<p. ej. codi-api.pey.mx>
make install
make test        # 86 pruebas, sin credenciales de AWS
make deploy
```

- La región está en [`cdk.json`](cdk.json).
- Con `STAGE=prod`, la tabla de DynamoDB, la llave KMS y la zona de DNS se **conservan** aunque se borre el stack, y la
  tabla tiene recuperación a un punto en el tiempo. La llave KMS rota sola cada año.
- `make deploy` crea dos stacks: **Data** (tabla y llave KMS) y **Api** (Lambdas, API Gateway, SQS, scheduler y
  alarmas).

## 2. Dominio propio para el API (≈30 minutos más la propagación de DNS)

Es el paso más importante para operar a largo plazo. La URL del webhook que cada comercio pega en
[portal.pey.mx](https://portal.pey.mx) es `https://<API_DOMAIN>/v1/webhooks/<merchantId>`. Con un dominio propio, esa
URL **nunca cambia**, aunque pey mueva el backend de cuenta o de región: los comercios no tienen que tocar nada.

`make help-domain` explica los pasos:

1. `make deploy API_DOMAIN_STEP=zone` crea solo la zona de Route 53.
2. En el DNS del dominio padre se crean los registros NS que da la salida `HostedZoneNameServers`.
3. `make deploy` crea el certificado, el dominio en API Gateway y los registros de alias (IPv4 e IPv6).

## 3. Alarmas (incluidas)

Con `ALARM_EMAIL`, llega un correo cuando:

- un aviso a una tienda se agotó los reintentos y quedó en la **cola de mensajes fallidos**;
- el API responde **5 o más errores 5xx** en 5 minutos;
- **cualquier Lambda** falla.

Los logs tienen retención de 30 días y no guardan cuerpos de las peticiones ni datos del comprador.

## 4. App de Shopify (≈1 hora)

1. En el [Dev Dashboard](https://dev.shopify.com/dashboard/) de la organización de pey, crear la app y poner su
   client ID en `config.local.mk` (`SHOPIFY_API_KEY`), junto con `API_URL` (el dominio del paso 2).
2. `make shopify-secret` guarda el client secret en SSM Parameter Store y `make deploy` agrega las rutas `/shopify/*`.
3. En la app → Settings → Access requests: activar **Network access** y pedir **Protected customer data, Level 1**
   con el motivo *App functionality*.
4. `make shopify-deploy` publica la app y su extensión.
5. Para que cualquier comercio la instale, se envía a revisión de la Shopify App Store. Mientras tanto se puede
   instalar con distribución personalizada en tiendas específicas.

## 5. Cómo se suma un comercio nuevo (pey no hace nada)

**WooCommerce**

1. Instala `cobro-ya.zip` desde Plugins → Añadir nuevo → Subir plugin.
2. En Ajustes → Cobro Ya pega su API key de pey y da clic en **Conectar**. El backend valida la key con pey, registra
   al comercio y la guarda cifrada; la key nunca se guarda en WordPress.
3. Copia la URL del webhook que le muestra la página, la configura en portal.pey.mx y pega el secreto `whsec_…`.
4. Activa CoDi en WooCommerce → Ajustes → Pagos.

**Shopify**

1. Instala la app y acepta los permisos (`read_orders`, `write_orders`).
2. En la página de configuración pega su API key, configura el webhook y elige el tiempo para pagar.
3. Crea el método de pago manual **Pagar con CoDi®** y agrega el bloque de Cobro Ya a las páginas de Gracias y de
   Estado del pedido.

## 6. Costos por escala

Estimación con precios de us-east-1, sin capa gratuita y sin el dominio propio (US$0.50 al mes por la zona de
Route 53):

| Tiendas | Pagos al mes | Costo AWS al mes |
|---:|---:|---:|
| 1,000 | 10,000 | ~US$2.76 |
| 10,000 | 100,000 | ~US$8.83 |
| 10,000 | 1,000,000 | ~US$58.91 |
| 50,000 | 5,000,000 | ~US$286 |

El costo depende de los **pagos**, no de las tiendas. Lo que más pesa a gran escala es DynamoDB, Lambda y los logs;
todo crece de forma lineal.

## 7. Límites conocidos

- **Reembolsos**: manuales, porque la API de pey todavía no tiene reembolsos.
- **Shopify**: los métodos de pago manuales no cobran dentro del checkout, así que el QR aparece en la página de
  Gracias con el pedido ya creado. Si no se paga a tiempo, Cobro Ya lo cancela y regresa el inventario.
- **Un webhook por API key** en pey: cada tienda usa su propia API key.
- **Páginas de pago de pey**: no vencen ni se pueden desactivar. Un pago que llega después de cancelar el pedido se
  etiqueta para reembolsarlo.
- **Solo MXN**, porque CoDi solo cobra en pesos.

## 8. Qué se transfiere

| Pieza | Cómo se transfiere |
|---|---|
| Código (backend, CDK, plugin, app de Shopify, pruebas y CI) | El repositorio de GitHub |
| Infraestructura | Se despliega desde cero en la cuenta de pey con `make deploy`; no hay recursos hechos a mano |
| App de Shopify | Se crea en la organización de pey con `make shopify-deploy` (client ID y secret nuevos) |
| Comercios ya conectados | Se vuelven a conectar con su API key: las llaves KMS no se pueden exportar entre cuentas, y hoy solo existen las tiendas demo |
| Plugin de WordPress | El zip del release; se puede publicar en el directorio de plugins de WordPress.org |

## 9. Siguientes pasos sugeridos

- Publicar el plugin en WordPress.org y la app en la Shopify App Store.
- Reembolsos desde el panel de la tienda cuando pey tenga API de reembolsos.
- Anticipos y pagos parciales: el backend ya distingue el estado `partial`.
