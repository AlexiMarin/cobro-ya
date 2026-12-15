import { useEffect, useState } from "preact/hooks";
import { API_URL } from "./config.js";

const POLL_PENDING_MS = 5000;
const POLL_PREPARING_MS = 3000;
const RETRY_ERROR_MS = 10000;
const FINAL_STATUSES = new Set(["paid", "cancelled", "expired", "not_codi", "not_configured"]);

/**
 * Asks the Cobro Ya backend for the CoDi QR of an order and keeps its status up to date.
 * The backend reads the amount from Shopify; the extension only sends the order id and its confirmation number.
 */
function useCharge(orderId, confirmation) {
  const [state, setState] = useState({ status: "loading" });

  useEffect(() => {
    if (!orderId || !confirmation) return undefined;
    let stopped = false;
    let timer;

    async function load() {
      let next = { status: "error" };
      let delay = RETRY_ERROR_MS;
      try {
        const token = await shopify.sessionToken.get();
        const query = new URLSearchParams({ orderId, confirmation });
        const response = await fetch(`${API_URL}/shopify/charge?${query}`, {
          headers: { Authorization: `Bearer ${token}` },
        });
        const body = await response.json();
        if (response.status === 202) {
          next = { status: "preparing" };
          delay = POLL_PREPARING_MS;
        } else if (response.status === 409) {
          next = { status: "not_configured" };
        } else if (response.ok) {
          next = body;
          delay = POLL_PENDING_MS;
        }
      } catch (error) {
        console.error("Cobro Ya: could not load the CoDi charge", error);
      }
      if (stopped) return;
      setState((previous) => ({ ...next, qrImageUrl: next.qrImageUrl || previous.qrImageUrl }));
      if (!FINAL_STATUSES.has(next.status)) timer = setTimeout(load, delay);
    }

    load();
    return () => {
      stopped = true;
      clearTimeout(timer);
    };
  }, [orderId, confirmation]);

  return state;
}

function useSecondsLeft(expiresAt) {
  const [now, setNow] = useState(() => Date.now());
  useEffect(() => {
    if (!expiresAt) return undefined;
    const interval = setInterval(() => setNow(Date.now()), 1000);
    return () => clearInterval(interval);
  }, [expiresAt]);
  return expiresAt ? Math.max(0, Math.floor(expiresAt - now / 1000)) : 0;
}

function formatCountdown(seconds) {
  const minutes = Math.floor(seconds / 60);
  return `${minutes}:${String(seconds % 60).padStart(2, "0")}`;
}

function formatAmount(amount) {
  return new Intl.NumberFormat("es-MX", { style: "currency", currency: "MXN" }).format(amount);
}

export function CodiQr({ orderId, confirmation }) {
  const t = (key, replacements) => shopify.i18n.translate(key, replacements);
  const charge = useCharge(orderId, confirmation);
  const secondsLeft = useSecondsLeft(charge.status === "pending" ? charge.expiresAt : 0);

  if (["not_codi", "not_configured"].includes(charge.status)) return null;

  if (charge.status === "paid") {
    return (
      <s-banner tone="success" heading={t("paidHeading")}>
        <s-text>{t("paidText")}</s-text>
      </s-banner>
    );
  }

  if (charge.status === "cancelled" || charge.status === "expired" || (charge.status === "pending" && !secondsLeft)) {
    return (
      <s-banner tone="critical" heading={t("expiredHeading")}>
        <s-text>{t("expiredText")}</s-text>
      </s-banner>
    );
  }

  if (charge.status === "partial") {
    return (
      <s-banner tone="warning" heading={t("partialHeading")}>
        <s-text>{t("partialText", { paid: formatAmount(charge.paidAmount), total: formatAmount(charge.amount) })}</s-text>
      </s-banner>
    );
  }

  if (charge.status === "error") {
    return (
      <s-banner tone="warning" heading={t("errorHeading")}>
        <s-text>{t("errorText")}</s-text>
      </s-banner>
    );
  }

  if (charge.status !== "pending") {
    return (
      <s-stack direction="inline" gap="base" alignItems="center">
        <s-spinner accessibilityLabel={t("loading")} />
        <s-text>{t("loading")}</s-text>
      </s-stack>
    );
  }

  return (
    <s-box border="base" padding="base" borderRadius="base">
      <s-stack gap="base" alignItems="center">
        <s-heading>{t("payHeading", { amount: formatAmount(charge.amount) })}</s-heading>
        <s-text>{t("payText")}</s-text>
        <s-box inlineSize="240px">
          <s-image src={charge.qrImageUrl} alt={t("qrAlt")} aspectRatio="1" />
        </s-box>
        <s-text type="strong">{t("timeLeft", { time: formatCountdown(secondsLeft) })}</s-text>
        {charge.payUrl && (
          <s-stack gap="small-200" alignItems="center">
            <s-text>{t("onPhone")}</s-text>
            <s-button href={charge.payUrl} target="_blank" variant="secondary">
              {t("payOnPhone")}
            </s-button>
          </s-stack>
        )}
        <s-text color="subdued">{t("waiting")}</s-text>
      </s-stack>
    </s-box>
  );
}
