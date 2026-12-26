import { useTranslation } from 'react-i18next';
import { LEGACY_PERIOD_KEYS, LEGACY_PERIOD_MAP, type PlanRecord } from '@/api/plan';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { getPanelSettings } from '@/lib/settings';

export function initialAssignment(plans?: PlanRecord[]) {
  return { planId: plans?.[0] ? String(plans[0].id) : '', period: 'month_price', amountYuan: '' };
}

type Assignment = ReturnType<typeof initialAssignment>;

interface Props {
  plans: PlanRecord[];
  value: Assignment;
  onChange: (next: Assignment) => void;
  amountPlaceholder?: string;
}

export function AssignOrderFields({ plans, value, onChange, amountPlaceholder }: Props) {
  const { t } = useTranslation();

  const changePlan = (planId: string, period: string) => {
    const prices = plans.find((plan) => String(plan.id) === planId)?.prices;
    const key = Object.keys(LEGACY_PERIOD_MAP).find((key) => LEGACY_PERIOD_MAP[key] === period);
    const price = key && prices ? prices[key as keyof typeof prices] : null;
    onChange({ planId, period, amountYuan: price == null ? value.amountYuan : String(price) });
  };

  return (
    <>
      <div className="space-y-1.5">
        <Label className="text-sm">{t('order.plan')}</Label>
        <Select
          value={value.planId}
          onValueChange={(v) => changePlan(v, value.period)}
        >
          <SelectTrigger>
            <SelectValue placeholder={t('order.selectPlan')} />
          </SelectTrigger>
          <SelectContent>
            {plans.map((p) => (
              <SelectItem key={p.id} value={String(p.id)}>
                {p.name}
              </SelectItem>
            ))}
          </SelectContent>
        </Select>
      </div>

      <div className="space-y-1.5">
        <Label className="text-sm">{t('order.period')}</Label>
        <Select
          value={value.period}
          onValueChange={(v) => changePlan(value.planId, v)}
        >
          <SelectTrigger>
            <SelectValue />
          </SelectTrigger>
          <SelectContent>
            {LEGACY_PERIOD_KEYS.map((p) => (
              <SelectItem key={p} value={p}>
                {t(`order.periods.${p}`, { defaultValue: p })}
              </SelectItem>
            ))}
          </SelectContent>
        </Select>
      </div>

      <div className="space-y-1.5">
        <Label className="text-sm">{t('order.amount')}</Label>
        <div className="relative flex items-center">
          <Input
            type="number"
            min={0}
            step="0.01"
            className="pr-12 font-mono text-sm"
            value={value.amountYuan}
            onChange={(e) => onChange({ ...value, amountYuan: e.target.value })}
            placeholder={amountPlaceholder}
          />
          <span className="pointer-events-none absolute right-3 text-xs text-muted-foreground">
            {getPanelSettings().currency}
          </span>
        </div>
      </div>
    </>
  );
}
