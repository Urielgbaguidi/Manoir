import { FilterField, filterInputClass } from "@/components/dashboard/admin/DataTable";

/** Deux champs « Du … au … » pour filtrer un tableau par période. */
export default function DateRangeFilter({
  label,
  from = "",
  to = "",
  onFromChange,
  onToChange
}: {
  label: string;
  from?: string;
  to?: string;
  onFromChange: (value: string) => void;
  onToChange: (value: string) => void;
}) {
  return (
    <>
      <FilterField label={label}>
        <input
          type="date"
          value={from}
          max={to || undefined}
          onChange={(event) => onFromChange(event.target.value)}
          className={filterInputClass}
        />
      </FilterField>
      <FilterField label="Au">
        <input
          type="date"
          value={to}
          min={from || undefined}
          onChange={(event) => onToChange(event.target.value)}
          className={filterInputClass}
        />
      </FilterField>
    </>
  );
}
