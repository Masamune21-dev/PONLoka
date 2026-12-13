import { computed, inject, type ComputedRef, type InjectionKey } from "vue";

export const defaultLimits = [-28, -25, -10, -8];
export const rxThresholds: InjectionKey<ComputedRef<number[]>> = Symbol("rx");

export function useRx() {
    const limits = inject(
        rxThresholds,
        computed(() => defaultLimits),
    );
    function rxLevel(value: number | null | undefined) {
        if (value == null || !Number.isFinite(value)) return "none";
        const [low, weak, strong, high] = limits.value;
        if (value <= low || value >= high) return "critical";
        if (value <= weak || value >= strong) return "warning";
        return "good";
    }
    return { limits, rxLevel };
}
