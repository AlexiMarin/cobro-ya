import "@shopify/ui-extensions/preact";
import { render } from "preact";
import { CodiQr } from "./CodiQr.jsx";

export default function () {
  render(<OrderStatusQr />, document.body);
}

function OrderStatusQr() {
  const order = shopify.order.value;
  return <CodiQr orderId={order?.id} confirmation={order?.confirmationNumber} />;
}
