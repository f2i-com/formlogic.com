import { useEffect, useState } from "react";
import { CreditCard } from "lucide-react";
import { api, type PlatformPlans } from "../../lib/api";
import { deferEffect } from "../../lib/deferredEffect";
import { announceSiteAiChanged, onSiteAiChanged } from "../../lib/siteAiEvents";
import { Button } from "../../components/ui/Button";
import { Input } from "../../components/ui/Input";
import { Textarea } from "../../components/ui/Textarea";
import { Panel } from "../../components/ui/Panel";
import { AdminSiteAiDesktop } from "./AdminSiteAiDesktop";

export function AdminPlansCard() {
  const [plans, setPlans] = useState<PlatformPlans | null>(null);
  const [savedPlans, setSavedPlans] = useState<PlatformPlans | null>(null);
  const [price, setPrice] = useState("5.00");
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState("");
  const [error, setError] = useState("");
  const load = async () => {
    setLoading(true);
    setError("");
    const result = await api.adminGetPlans();
    setLoading(false);
    if (!result.data) {
      setError(result.error || "Could not load plans.");
      return;
    }
    setPlans(result.data.plans);
    setSavedPlans(result.data.plans);
    setPrice((result.data.plans.pricePerMonthCents / 100).toFixed(2));
  };
  useEffect(() => deferEffect(() => {
    void load();
  }), []);
  // The AI for apps card's checklist can turn Site AI on too: show its switch as the server has it,
  // leaving whatever else is being edited here alone.
  useEffect(() => onSiteAiChanged(() => {
    void api.adminGetPlans().then((result) => {
      if (!result.data) return;
      const siteAiEnabled = result.data.plans.siteAiEnabled;
      setPlans((current) => (current ? { ...current, siteAiEnabled } : current));
      setSavedPlans((current) => (current ? { ...current, siteAiEnabled } : current));
    });
  }), []);
  const save = async () => {
    if (!plans) return;
    const cents = Math.round(Number(price) * 100);
    if (!/^\d+(\.\d{1,2})?$/.test(price) || cents < 100 || cents > 100000) {
      setError(
        "Enter a price from $1.00 to $1,000.00, with at most two decimal places.",
      );
      return;
    }
    setBusy(true);
    setError("");
    setMessage("");
    try {
      const result = await api.adminPutPlans({
        ...plans,
        pricePerMonthCents: cents,
      });
      if (!result.data) {
        setError(result.error || "Could not save plans.");
        return;
      }
      setPlans(result.data.plans);
      setSavedPlans(result.data.plans);
      setPrice((result.data.plans.pricePerMonthCents / 100).toFixed(2));
      announceSiteAiChanged();
      setMessage(
        "Plan settings saved. The landing page and checkout use these settings.",
      );
    } finally {
      setBusy(false);
    }
  };
  const dirty = !!plans && !!savedPlans && (JSON.stringify(plans) !== JSON.stringify(savedPlans) || price !== (savedPlans.pricePerMonthCents / 100).toFixed(2));
  const reset = () => {
    if (!savedPlans) return;
    setPlans(savedPlans);
    setPrice((savedPlans.pricePerMonthCents / 100).toFixed(2));
    setError('');
    setMessage('');
  };
  return (
    // The panel sizes its own fields: two across once it is wide enough, whatever the screen.
    <Panel
      className="@container"
      title="Plans & bring your own AI"
      icon={<CreditCard className="h-4 w-4" />}
      description="Free access stays available. Optional support is prepaid in 30-day periods, with no auto-renewal. Changes affect new orders; existing orders retain their agreed price."
    >
      <div className="space-y-4">
        {error && (
          <p role="alert" className="text-sm text-red-600 dark:text-red-400">
            {error}
          </p>
        )}
        {!plans && loading ? <p role="status" className="text-sm text-gray-500 dark:text-slate-400">Loading plan settings…</p> : !plans ? (
          <Button variant="outline" size="sm" onClick={() => void load()}>
            Retry loading plans
          </Button>
        ) : (
          <fieldset disabled={busy} onChange={() => setMessage('')} className="min-w-0 space-y-4">
            <div className="grid gap-x-4 gap-y-3 @md:grid-cols-2">
              <Input
                label="Free plan name"
                value={plans.freeName}
                maxLength={60}
                onChange={(e) =>
                  setPlans({ ...plans, freeName: e.target.value })
                }
              />
              <Input
                label="Paid plan name"
                value={plans.paidName}
                maxLength={60}
                onChange={(e) =>
                  setPlans({ ...plans, paidName: e.target.value })
                }
              />
              <Textarea
                label="Free plan description"
                rows={3}
                value={plans.freeDescription}
                maxLength={300}
                onChange={(e) =>
                  setPlans({ ...plans, freeDescription: e.target.value })
                }
              />
              <Textarea
                label="Paid plan description"
                rows={3}
                value={plans.paidDescription}
                maxLength={300}
                onChange={(e) =>
                  setPlans({ ...plans, paidDescription: e.target.value })
                }
              />
              <Input
                label="Price per 30 days (USD)"
                inputMode="decimal"
                value={price}
                onChange={(e) => setPrice(e.target.value)}
              />
            </div>
            <label className="flex items-start gap-3 rounded-xl border border-gray-200 p-3 dark:border-slate-700">
              <input
                type="checkbox"
                className="mt-0.5 h-4 w-4 flex-none"
                checked={plans.paymentsEnabled}
                onChange={(e) =>
                  setPlans({ ...plans, paymentsEnabled: e.target.checked })
                }
              />
              <span>
                <strong className="block text-sm font-medium text-gray-900 dark:text-white">
                  Enable optional paid plan
                </strong>
                <span className="block text-xs leading-5 text-gray-500 dark:text-slate-400">
                  Off by default. Checkout also requires configured PayPal
                  credentials. Public beta mode keeps checkout disabled.
                </span>
              </span>
            </label>
            <label className="flex items-start gap-3 rounded-xl border border-gray-200 p-3 dark:border-slate-700">
              <input
                type="checkbox"
                className="mt-0.5 h-4 w-4 flex-none"
                checked={plans.siteAiEnabled}
                onChange={(e) =>
                  setPlans({ ...plans, siteAiEnabled: e.target.checked })
                }
              />
              <span>
                <strong className="block text-sm font-medium text-gray-900 dark:text-white">
                  Offer operator-funded Site AI
                </strong>
                <span className="block text-xs leading-5 text-gray-500 dark:text-slate-400">
                  Off by default. Users bring their own AI. Enabling this
                  permits use of your configured server AI provider and may
                  incur provider charges.
                </span>
              </span>
            </label>
            <AdminSiteAiDesktop />
            <div className="flex flex-wrap items-center gap-x-3 gap-y-2">
              <Button size="sm" onClick={() => void save()} isLoading={busy} disabled={!dirty}>Save plan settings</Button>
              {dirty && <Button size="sm" variant="ghost" onClick={reset}>Discard changes</Button>}
              {dirty && <span className="text-xs text-amber-700 dark:text-amber-300">Unsaved changes</span>}
            </div>
            {message && (
              <p
                role="status"
                className="text-sm text-green-700 dark:text-green-300"
              >
                {message}
              </p>
            )}
          </fieldset>
        )}
      </div>
    </Panel>
  );
}
