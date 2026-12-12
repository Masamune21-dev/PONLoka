// Same boundaries as the legacy SmartOLT monitor, before display rounding.
export function rxLevel(value: number | null | undefined) {
    if (value == null || !Number.isFinite(value)) return "none";
    if (value <= -28 || value >= -8) return "critical";
    if (value <= -25 || value >= -10) return "warning";
    return "good";
}
