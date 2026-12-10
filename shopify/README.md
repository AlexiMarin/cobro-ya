# Cobro Ya para Shopify

Cobra con CoDi® en tu tienda Shopify: el cliente elige **Pagar con CoDi®** en el checkout y, al confirmar su pedido, ve
un código QR en la página de Gracias para pagar desde la app de su banco. El pedido se marca como pagado solo cuando
llega el pago, y si no se paga a tiempo se cancela y el inventario vuelve a estar disponible.

Usa el mismo backend que el plugin de WordPress (AWS Lambda + DynamoDB, desplegado con CDK) y la API de pey con la
API key de cada comercio: el dinero llega directo a su cuenta.

## Cómo funciona

```
Checkout → "Pagar con CoDi®" (método de pago manual) → pedido con pago pendiente
  → página de Gracias: la extensión pide el QR al backend (session token + número de confirmación)
  → el backend lee el monto del pedido en Shopify y crea el QR en pey
  → el cliente paga → webhook de pey → el backend marca el pedido como pagado (orderMarkAsPaid)
  → si el tiempo para pagar termina sin pago → orderCancel con restock y aviso al cliente
```

- El monto siempre sale del pedido en Shopify, nunca de la extensión.
- Solo quien tiene el número de confirmación del pedido (lo ve el comprador y le llega por correo) puede ver su QR.
- Un QR por pedido. El tiempo para pagar lo elige el comercio (10 a 60 minutos).
- Antes de cancelar, el backend le pregunta a pey si hubo pago. Si aun así llega un pago después de cancelar, el
  pedido recibe la etiqueta `cobro-ya-pago-tardio` y se registra un error en los logs (dispara la alarma).
- Reembolsos: manuales, porque pey todavía no tiene API de reembolsos.

## Instalar (operador del backend)

Requisitos: el backend desplegado (`make deploy`), [Shopify CLI](https://shopify.dev/docs/api/shopify-cli) y una
cuenta en el [Dev Dashboard](https://dev.shopify.com/dashboard/) de Shopify.

1. En el Dev Dashboard crea una app y copia su **client ID** y su **client secret**.
2. En `config.local.mk` pon `SHOPIFY_API_KEY` (client ID) y `API_URL` (la salida `ApiUrl` de `make deploy`).
3. `make shopify-secret`: guarda el client secret en SSM Parameter Store (SecureString). Nunca va en el repo.
4. `make deploy`: con `SHOPIFY_API_KEY` el stack agrega la Lambda y las rutas `/shopify/*`.
5. En el Dev Dashboard → tu app → Settings → **Access requests**:
   - **Network access** → Enable (se aprueba al instante).
   - **Protected customer data** → Manage → **Level 1: Customer data** → Select, con el motivo **App functionality**.
     Sin esto Shopify no deja leer el pedido. No hace falta ningún campo de Level 2 (nombre, email, teléfono,
     dirección).
6. `make shopify-deploy`: genera `shopify/shopify.app.toml` y la configuración de la extensión, y publica la app.

## Activar en una tienda (comercio)

1. Instala la app con el enlace de instalación del Dev Dashboard y acepta los permisos (`read_orders`, `write_orders`).
2. En la página de Cobro Ya que se abre:
   1. Pega tu **API key de pey**.
   2. En [portal.pey.mx](https://portal.pey.mx) → Webhooks, pega la URL que te muestra la página y copia aquí el
      secreto (`whsec_…`).
   3. Elige el **tiempo para pagar**.
3. En Shopify → Configuración → Pagos → **Métodos de pago manuales** → crea uno llamado **Pagar con CoDi®**.
4. En Configuración → **Checkout** → **Editar**: en el selector de páginas de arriba elige **Gracias** (Thank you),
   agrega el bloque de la app **Cobro Ya** y guarda. Repite en **Estado del pedido** (Order status).

## Probar

1. Haz un pedido de $1 MXN eligiendo **Pagar con CoDi®** (pey no tiene sandbox: el cobro es real).
2. La página de Gracias muestra el QR y la cuenta regresiva. Págalo desde la app de tu banco.
3. En unos segundos la página dice **Pago recibido** y el pedido aparece como **Pagado** en Shopify.
4. Para probar la cancelación, haz otro pedido y no lo pagues: entre 1 y 5 minutos después del tiempo límite el
   pedido aparece cancelado y el inventario regresa.

## Archivos

| Archivo | Qué es |
|---|---|
| `shopify.app.toml.template` | Configuración de la app (URLs, scopes, webhooks). `make shopify-config` genera `shopify.app.toml` |
| `extensions/cobro-ya-qr/` | Checkout UI extension (Preact) para Gracias y Estado del pedido |
| `../backend/src/cobro_ya/shopify.py` | OAuth con tokens que expiran, firmas de Shopify y Admin GraphQL |
| `../backend/src/cobro_ya/handlers/shopify.py` | Rutas `/shopify/*`: instalación, configuración, QR del pedido y webhooks |
