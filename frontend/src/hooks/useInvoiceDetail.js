import { useCallback, useEffect, useState } from "react";
import { parseApiError } from "../api/http.js";
import { invoicesApi } from "../api/services.js";

/** Fetches full invoice details (client, property, plan, payment allocations) when an invoice is selected. */
export default function useInvoiceDetail(invoice) {
  const [detail, setDetail] = useState(null);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState(null);
  const [tick, setTick] = useState(0);

  useEffect(() => {
    if (!invoice?.dbId) {
      setDetail(null);
      setLoading(false);
      setError(null);
      return;
    }

    let cancelled = false;
    setDetail(null);
    setLoading(true);
    setError(null);

    invoicesApi
      .get(invoice.dbId)
      .then((res) => {
        if (!cancelled) setDetail(res);
      })
      .catch((err) => {
        if (!cancelled) setError(parseApiError(err));
      })
      .finally(() => {
        if (!cancelled) setLoading(false);
      });

    return () => {
      cancelled = true;
    };
  }, [invoice?.dbId, tick]);

  const reload = useCallback(() => setTick((t) => t + 1), []);

  return { data: detail || invoice, detail, loading, error, reload };
}
