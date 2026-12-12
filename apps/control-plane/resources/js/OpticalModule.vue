<script setup lang="ts">
import { ref, computed } from "vue";
import { Cpu, RefreshCw } from "@lucide/vue";
import { useProvision } from "./provision";
import { wibStamp } from "./time";
export type Optics = {
    state: "unknown" | "absent" | "present";
    at: string;
    values?: Record<string, string | number>;
    warnings?: string[];
};
const p = defineProps<{
    en: boolean;
    url: string;
    port?: string;
    name: string;
    data?: Optics;
    enabled?: boolean;
}>();
const t = (a: string, b: string) => (p.en ? b : a);
const { busy, run } = useProvision(p.url, p.en);
const reading = ref<Optics>(),
    optics = computed(() => p.data ?? reading.value);
const fields = computed(() => [
    ["txpower", "TX", "dBm"],
    ["rxpower", "RX", "dBm"],
    ["temperature", t("Suhu", "Temperature"), "°C"],
    ["supply-vol", t("Tegangan", "Voltage"), "V"],
    ["txbias-current", "Bias", "mA"],
    ["wavelength", t("Panjang gelombang", "Wavelength"), "nm"],
]);
const identity = computed(() =>
    [
        ["module-type", t("Tipe modul", "Module type")],
        ["vendor-name", "Vendor"],
        ["vendor-pn", "Part number"],
        ["vendor-sn", t("Nomor seri", "Serial number")],
        ["connector", t("Konektor", "Connector")],
    ].filter(([key]) => optics.value?.values?.[key] != null),
);
async function read() {
    const res = await run(
        "optics",
        { port_id: p.port },
        t("Baca modul optik?", "Read optical module?"),
        p.name + " · show interface optical-module-info",
        true,
    );
    if (res) reading.value = res;
}
</script>
<template>
    <div class="optics">
        <div class="work-actions">
            <h2><Cpu />{{ t("Modul optik", "Optical module") }} · SFP</h2>
            <small v-if="optics">{{ wibStamp(optics.at, en) }}</small>
            <button
                v-if="port && enabled"
                type="button"
                :disabled="busy"
                @click="read"
            >
                <RefreshCw :class="{ rotating: busy }" />{{
                    t("Baca SFP", "Read SFP")
                }}
            </button>
        </div>
        <template v-if="optics?.state === 'present'">
            <strong :class="optics.warnings?.length ? 'warn' : 'online'">{{
                optics.warnings?.length
                    ? t("Nilai di luar batas modul", "Outside module limits")
                    : t("Modul terdeteksi", "Module detected")
            }}</strong>
            <div class="work-grid port-metrics">
                <div v-for="[key, label, unit] in fields" :key="key">
                    <small>{{ label }}</small><strong
                        :class="{ bad: optics.warnings?.includes(key) }"
                        >{{
                            optics.values?.[key] != null
                                ? optics.values[key] + (unit ? " " + unit : "")
                                : "—"
                        }}{{
                            optics.warnings?.includes(key) ? " ⚠" : ""
                        }}</strong
                    >
                </div>
            </div>
            <dl v-if="identity.length">
                <div v-for="[key, label] in identity" :key="key">
                    <dt>{{ label }}</dt>
                    <dd>{{ optics.values?.[key] }}</dd>
                </div>
            </dl>
        </template>
        <p v-else-if="optics">
            {{
                optics.state === "absent"
                    ? t("Modul tidak terpasang.", "Module absent.")
                    : t(
                          "OLT tidak melaporkan data modul.",
                          "No module readings reported.",
                      )
            }}
        </p>
        <p v-else>
            {{
                enabled
                    ? t(
                          "Baca SFP untuk melihat daya optik dan suhu di sisi OLT.",
                          "Read the module for OLT optical power and temperature.",
                      )
                    : t(
                          "Pembacaan SFP memerlukan profil Telnet dan izin koneksi.",
                          "SFP diagnostics require a Telnet profile and connection access.",
                      )
            }}
        </p>
    </div>
</template>
<style scoped>
.optics {
    display: grid;
    gap: 14px;
    border-block: 1px solid var(--line);
    padding-block: 16px;
}
.optics p {
    margin: 0;
    color: var(--muted);
}
.optics strong {
    overflow-wrap: anywhere;
    font-variant-numeric: tabular-nums;
}
dl {
    display: flex;
    flex-wrap: wrap;
    gap: 12px 28px;
    margin: 0;
}
dt {
    color: var(--muted);
    font-size: 13px;
}
dd {
    margin: 4px 0 0;
    font-weight: 600;
    overflow-wrap: anywhere;
}
</style>
