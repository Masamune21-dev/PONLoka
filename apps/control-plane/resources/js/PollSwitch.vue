<script setup lang="ts">
import { ref } from "vue";
import { router } from "@inertiajs/vue3";
import { Activity, Pause, Play } from "@lucide/vue";
import { confirmAction, notify } from "./feedback";

const p = defineProps<{
    enabled: boolean;
    en: boolean;
    root: string;
    editable: boolean;
}>();
const t = (id: string, en: string) => (p.en ? en : id);
const busy = ref(false);
async function toggle() {
    if (busy.value) return;
    const stop = p.enabled;
    const title = stop
        ? t("Matikan polling", "Turn off polling")
        : t("Aktifkan polling", "Turn on polling");
    if (
        !(await confirmAction(
            title + " " + t("untuk semua OLT?", "for all OLTs?"),
            stop
                ? t(
                      "Antrean dibatalkan dan hasil polling yang sedang berjalan akan diabaikan. Status ONU, grafik, dan alarm LOS tidak diperbarui sampai polling aktif kembali.",
                      "Queued checks will be cancelled and in-flight results discarded. ONU status, charts and LOS alarms will stop updating until polling resumes.",
                  )
                : t(
                      "Polling dimulai pada jadwal berikutnya. OLT yang dimatikan satu per satu tetap nonaktif.",
                      "Checks resume on the next scheduled run. Individually paused OLTs stay paused.",
                  ),
            title,
            p.en,
        ))
    )
        return;
    busy.value = true;
    router.post(
        p.root + "/polling",
        { action: stop ? "pause" : "resume" },
        {
            preserveScroll: true,
            onSuccess: () =>
                notify(
                    stop
                        ? t(
                              "Polling jaringan dimatikan.",
                              "Network polling turned off.",
                          )
                        : t(
                              "Polling jaringan diaktifkan.",
                              "Network polling turned on.",
                          ),
                ),
            onError: () =>
                notify(
                    t("Gagal mengubah polling.", "Could not change polling."),
                    "error",
                ),
            onFinish: () => {
                busy.value = false;
            },
        },
    );
}
</script>
<template>
    <section class="panel work work-switch">
        <div class="work-actions">
            <h2>
                <Activity />Polling SNMP
                <span class="state" :class="enabled ? 'online' : 'warn'">{{
                    enabled ? t("Aktif", "On") : t("Nonaktif", "Off")
                }}</span>
            </h2>
            <button
                v-if="editable"
                type="button"
                :disabled="busy"
                :class="{ primary: !enabled }"
                @click="toggle"
            >
                <Pause v-if="enabled" /><Play v-else />{{
                    enabled
                        ? t("Matikan polling", "Turn off polling")
                        : t("Aktifkan polling", "Turn on polling")
                }}
            </button>
        </div>
        <p>
            {{
                enabled
                    ? t(
                          "Semua lokasi · OLT yang tidak dijeda diperiksa setiap menit.",
                          "All sites · OLTs are checked every minute unless individually paused.",
                      )
                    : t(
                          "Semua lokasi · Status perangkat dan alarm menampilkan data terakhir sebelum polling dimatikan.",
                          "All sites · Device status and alarms show the last data collected before polling stopped.",
                      )
            }}
        </p>
    </section>
</template>
<style scoped>
.work-switch {
    gap: 6px;
}
.work-switch p {
    margin: 0;
}
</style>
