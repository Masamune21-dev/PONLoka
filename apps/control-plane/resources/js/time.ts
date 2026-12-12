// API timestamps include their UTC offset. Only localize at the display boundary.
const date = { day: "numeric", month: "short" } as const;
const clock = { hour: "2-digit", minute: "2-digit" } as const;
const formats = {
    full: { ...date, year: "numeric", ...clock, second: "2-digit" },
    compact: { ...date, ...clock, second: "2-digit" },
    minute: { ...date, year: "numeric", ...clock },
    date: { ...date, year: "numeric" },
    day: date,
    clock,
} as const;
const cache = new Map<string, Intl.DateTimeFormat>();

export function formatWib(
    value: string | number,
    en: boolean,
    style: keyof typeof formats = "full",
) {
    const key = style + en;
    let formatter = cache.get(key);
    if (!formatter) {
        formatter = new Intl.DateTimeFormat(
            en || style === "clock" ? "en-GB" : "id-ID",
            {
                ...formats[style],
                timeZone: "Asia/Jakarta",
                hourCycle: "h23",
            },
        );
        cache.set(key, formatter);
    }
    const at = new Date(value);
    return Number.isFinite(at.getTime()) ? formatter.format(at) : "—";
}

export function wibStamp(value: string | number, en = false) {
    const text = formatWib(value, en);
    return text === "—" ? text : text + " WIB";
}
