import React, { useMemo, useState } from "react";
import { Link } from "react-router-dom";
import PageHeader from "../../components/PageHeader.jsx";
import Card from "../../components/Card.jsx";
import Table from "../../components/Table.jsx";
import StatusBadge from "../../components/StatusBadge.jsx";
import InvoiceActions from "../../components/InvoiceActions.jsx";
import InvoiceDetailModal from "../../components/InvoiceDetailModal.jsx";
import InvoiceReceiptModal from "../../components/InvoiceReceiptModal.jsx";
import ErrorState from "../../components/ErrorState.jsx";
import SearchInput from "../../components/SearchInput.jsx";
import useFetch from "../../hooks/useFetch.js";
import { invoicesApi } from "../../api/services.js";
import { formatCurrency, formatDate } from "../../utils/format.js";

const FILTERS = ["All", "Overdue", "Due Soon", "Upcoming", "Paid"];

export default function Invoices() {
  const [filter, setFilter] = useState("All");
  const [query, setQuery] = useState("");
  const [viewingInvoice, setViewingInvoice] = useState(null);
  const [receiptInvoice, setReceiptInvoice] = useState(null);
  const { data: rows, loading, error, reload } = useFetch(
    () => invoicesApi.list(filter === "All" ? {} : { status: filter }),
    [filter]
  );

  const filteredRows = useMemo(() => {
    const list = rows || [];
    const q = query.trim().toLowerCase();
    if (!q) return list;
    return list.filter((r) =>
      [r.id, r.clientName, r.period, r.status].some((v) =>
        String(v ?? "").toLowerCase().includes(q)
      )
    );
  }, [rows, query]);
  const handleNotify = (invoice, kind) => invoicesApi.notify(invoice.dbId, kind);
  const columns = [
    { key: "id", header: "Invoice #", render: (r) => <span className="num">{r.id}</span> },
    {
      key: "clientName",
      header: "Client",
      render: (r) => (
        <Link to={`/clients/${r.clientId}`} className="font-medium text-ink hover:text-accent">
          {r.clientName}
        </Link>
      ),
    },
    { key: "period", header: "Period" },
    { key: "amount", header: "Amount", render: (r) => <span className="num">{formatCurrency(r.amount)}{r.lateFee > 0 && <span className="block text-xs font-normal text-red-600">+ {formatCurrency(r.lateFee)} late fee</span>}</span> },
    { key: "paidAmount", header: "Paid", render: (r) => <span className="num">{formatCurrency(r.paidAmount)}</span> },
    { key: "dueDate", header: "Due Date", render: (r) => <span className="num">{formatDate(r.dueDate)}</span> },
    { key: "status", header: "Status", render: (r) => <StatusBadge status={r.status} /> },
    {
      key: "action",
      header: "Action",
      render: (r) => (
        <InvoiceActions
          invoice={r}
          onNotify={handleNotify}
          onView={setViewingInvoice}
          onReceipt={setReceiptInvoice}
        />
      ),
    },
  ];

  return (
    <div>
       <PageHeader title="Invoices" subtitle="Installment invoices generated for every client." />
     
      <Card>
        <div className="mb-4 flex flex-col gap-3 lg:flex-row lg:items-center">
          <SearchInput
            value={query}
            onChange={setQuery}
            placeholder="Search by invoice #, client, period, or status…"
            className="flex-1"
          />
          <div className="flex w-fit shrink-0 flex-wrap gap-1 rounded-lg bg-gray-100 p-1 text-sm">
            {FILTERS.map((f) => (
              <button
                key={f}
                onClick={() => setFilter(f)}
                className={`rounded-md px-3 py-1.5 font-medium transition-colors ${
                  filter === f ? "bg-white text-ink shadow-sm" : "text-gray-500 hover:text-ink"
                }`}
              >
                {f}
              </button>
            ))}
          </div>
        </div>

        {error ? (
          <ErrorState error={error} onRetry={reload} />
        ) : (
          <Table
            columns={columns}
            rows={filteredRows}
            loading={loading}
            emptyTitle={query.trim() ? "No matching invoices" : "No invoices in this view"}
            emptyBody={query.trim() ? "Try a different search or filter." : "Try a different filter."}
          />
        )}
      </Card>

      <InvoiceDetailModal invoice={viewingInvoice} onClose={() => setViewingInvoice(null)} />
      <InvoiceReceiptModal invoice={receiptInvoice} onClose={() => setReceiptInvoice(null)} />
    </div>
  );
}
