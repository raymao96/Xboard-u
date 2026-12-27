import { CodeEditor } from '@/components/shared/CodeEditor';
import { numericInput, selectOptions, switchValue } from '@/plugins/fields';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import { Textarea } from '@/components/ui/textarea';

export interface DynamicFieldSchema {
  type: string;
  label?: string;
  placeholder?: string;
  description?: string;
  value?: unknown;
  required?: boolean;
  options?: Record<string, string> | Array<{ label: string; value: string | number | boolean | null }>;
}

interface DynamicConfigFieldsProps {
  schema: Record<string, DynamicFieldSchema>;
  plugin?: boolean;
  disabled?: boolean;
  values: Record<string, unknown>;
  onChange: (key: string, value: unknown) => void;
}

function normalizeOptions(
  options: DynamicFieldSchema['options'],
): Array<{ label: string; value: string }> {
  if (!options) return [];
  if (Array.isArray(options)) {
    return options.map((o) => ({ label: String(o.label), value: String(o.value) }));
  }
  return Object.entries(options).map(([value, label]) => ({
    value,
    label: String(label),
  }));
}

export function DynamicConfigFields({
  schema,
  values,
  onChange,
  plugin = false,
  disabled = false,
}: DynamicConfigFieldsProps) {
  const entries = Object.entries(schema);
  if (entries.length === 0) return null;

  return (
    <div className="space-y-4">
      {entries.map(([key, field]) => {
        const currentValue = plugin
          ? (Object.hasOwn(values, key) ? values[key] : undefined)
          : values[key] ?? field.value ?? '';
        const type = (field.type || 'string').toLowerCase();
        const label = (field.label || key) + (plugin && field.required ? ' *' : '');

        if (plugin && (type === 'json' || type === 'yaml')) {
          return (
            <div key={key} className="min-w-0 space-y-1.5" role="group" aria-label={label}>
              <Label>{label}</Label>
              <CodeEditor
                height="170px"
                language={type}
                ariaLabel={label}
                placeholder={field.placeholder}
                templateTools={null}
                allowEmpty
                readOnly={disabled}
                value={String(currentValue ?? '')}
                onChange={(value) => onChange(key, value)}
              />
              {field.description && (
                <p className="text-xs text-muted-foreground">{field.description}</p>
              )}
            </div>
          );
        }

        if (type === 'boolean' || type === 'switch') {
          return (
            <div
              key={key}
              className="flex items-start justify-between gap-4 rounded-lg border p-3"
            >
              <div className="space-y-0.5">
                <Label htmlFor={`dyn-${key}`}>{label}</Label>
                {field.description && (
                  <p className="text-xs text-muted-foreground">{field.description}</p>
                )}
              </div>
              <Switch
                id={`dyn-${key}`}
                disabled={disabled}
                checked={plugin ? switchValue(currentValue) === true : Boolean(currentValue)}
                onCheckedChange={(checked) => onChange(key, checked)}
              />
            </div>
          );
        }

        if (type === 'select') {
          const choices = selectOptions(field.options);
          // Radix reserves an empty string for the placeholder. Keep keys out of the payload.
          const opts = plugin
            ? choices.map(({ label }, index) => ({ label, value: String(index) }))
            : normalizeOptions(field.options);
          const selected = choices.findIndex((opt) => opt.value === currentValue);
          return (
            <div key={key} className="space-y-1.5">
              <Label htmlFor={`dyn-${key}`}>{label}</Label>
              <Select
                disabled={disabled}
                value={plugin ? (selected < 0 ? '' : String(selected)) : String(currentValue ?? '')}
                onValueChange={(v) => {
                  if (!plugin) onChange(key, v);
                  else if (v && choices[Number(v)]) onChange(key, choices[Number(v)].value);
                }}
              >
                <SelectTrigger id={`dyn-${key}`}>
                  <SelectValue placeholder={field.placeholder || label} />
                </SelectTrigger>
                <SelectContent>
                  {opts.map((opt) => (
                    <SelectItem key={opt.value} value={opt.value}>
                      {opt.label}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
              {field.description && (
                <p className="text-xs text-muted-foreground">{field.description}</p>
              )}
            </div>
          );
        }

        if (type === 'text' || type === 'textarea') {
          return (
            <div key={key} className="space-y-1.5">
              <Label htmlFor={`dyn-${key}`}>{label}</Label>
              <Textarea
                id={`dyn-${key}`}
                rows={4}
                disabled={disabled}
                placeholder={field.placeholder}
                value={String(currentValue ?? '')}
                onChange={(e) => onChange(key, e.target.value)}
              />
              {field.description && (
                <p className="text-xs text-muted-foreground">{field.description}</p>
              )}
            </div>
          );
        }

        const percentage = plugin && type === 'percentage';
        const numeric = percentage || type === 'number' || type === 'integer';
        return (
          <div key={key} className="space-y-1.5">
            <Label htmlFor={`dyn-${key}`}>{label}</Label>
            <div className="relative">
              <Input
                id={`dyn-${key}`}
                type={numeric ? 'number' : 'text'}
                disabled={disabled}
                min={percentage ? 0 : undefined}
                max={percentage ? 100 : undefined}
                step={plugin && numeric && type !== 'integer' ? 'any' : undefined}
                className={percentage ? 'pr-9' : undefined}
                placeholder={field.placeholder}
                value={String(currentValue ?? '')}
                onChange={(e) => {
                  const raw = e.target.value;
                  if (plugin && numeric) onChange(key, numericInput(type, raw));
                  else onChange(key, numeric && raw !== '' ? Number(raw) : raw);
                }}
              />
              {percentage && (
                <span className="pointer-events-none absolute right-3 top-1/2 -translate-y-1/2 text-muted-foreground">%</span>
              )}
            </div>
            {field.description && (
              <p className="text-xs text-muted-foreground">{field.description}</p>
            )}
          </div>
        );
      })}
    </div>
  );
}
