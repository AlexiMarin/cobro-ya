import "@shopify/ui-extensions/preact";
import { render } from "preact";
import { CodiQr } from "./CodiQr.jsx";

export default function () {
  render(<ThankYouQr />, document.body);
}

function ThankYouQr() {
  // On the Thank you page the order may still be being created; the backend answers 202 until it exists.
  const confirmation = shopify.orderConfirmation.value;
  return <CodiQr orderId={confirmation?.order?.id} confirmation={confirmation?.number} />;
}
