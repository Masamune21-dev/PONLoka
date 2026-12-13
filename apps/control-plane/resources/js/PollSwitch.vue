<script setup lang="ts">
import { ref } from "vue";
import { router } from "@inertiajs/vue3";
import { Activity, Pause, Play } from "@lucide/vue";
import { confirmAction, notify } from "./feedback";

type PollDevice = {
    id: string;
    name: string;
    site: string;
    enabled: boolean;
    editable: boolean;
};
const p = defineProps<{
    devices?: PollDevice[];
    enabled: boolean;
    en: boolean;
    root: string;
    editable: boolean;
}>();
const t = (id: string, en: string) => (p.en ? en : id);
const busy = ref(false);
async function toggle(device?: PollDevice) {
    if (busy.value) return;
    const stop = device?.enabled ?? p.enabled;
    const title = stop
        ? t("Matikan polling", "Turn off polling")
        : t("Aktifkan polling", "Turn on polling");
    if (
        !(await confirmAction(
            device
                ? title + " · " + device.name + "?"
                : title + " " + t("untuk semua OLT?", "for all OLTs?"),
            device
                ? stop
                    ? t(
                          "Status ONU dan alarm LOS pada OLT ini tidak akan diperbarui. Aksi yang memerlukan polling juga tidak tersedia. OLT lain tetap mengikuti pengaturannya.",
                          "ONU status and LOS alarms for this OLT will stop updating. Actions requiring polling will be unavailable. Other OLTs are unaffected.",
                      )
                    : p.enabled
                      ? t(
                            "OLT ini akan masuk antrean polling pada siklus berikutnya.",
                            "This OLT will be polled on the next cycle.",
                        )
                      : t(
                            "Pilihan akan disimpan. Pemeriksaan baru dimulai sesudah polling jaringan aktif.",
                            "Your choice will be saved. Checks start when network polling resumes.",
                        )
                : stop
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
        device ? p.root + "/olts/" + device.id + "/poll" : p.root + "/polling",
        { action: stop ? "pause" : "resume" },
        {
            preserveScroll: true,
            onSuccess: () =>
                notify(
                    device
                        ? device.name +
                              " · " +
                              (stop
                                  ? t("Polling dimatikan.", "Polling off.")
                                  : p.enabled
                                    ? t("Polling diaktifkan.", "Polling on.")
                                    : t(
                                          "Menunggu polling jaringan aktif.",
                                          "Waiting for network polling.",
                                      ))
                        : stop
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
                @click="toggle()"
            >
                <Pause v-if="enabled" /><Play v-else />{{
                    enabled
                        ? t(
                              "Matikan polling semua OLT",
                              "Turn off polling for all OLTs",
                          )
                        : t(
                              "Aktifkan polling jaringan",
                              "Turn on network polling",
                          )
                }}
            </button>
        </div>
        <p>
            {{
                enabled
                    ? t(
                          "Semua lokasi · OLT yang tidak dijeda diperiksa sesuai interval masing-masing.",
                          "All sites · OLTs are checked at their configured intervals unless paused.",
                      )
                    : t(
                          "Semua lokasi · Status perangkat dan alarm menampilkan data terakhir sebelum polling dimatikan.",
                          "All sites · Device status and alarms show the last data collected before polling stopped.",
                      )
            }}
        </p>
        <div v-if="devices?.length" class="targets">
            <h3>{{ t("Polling per OLT", "Polling by OLT") }}</h3>
            <div v-for="olt in devices" :key="olt.id" class="target">
                <div>
                    <strong>{{ olt.name }}</strong
                    ><small>{{ olt.site }}</small>
                </div>
                <span
                    class="state"
                    :class="enabled && olt.enabled ? 'online' : 'warn'"
                >
                    {{
                        !olt.enabled
                            ? t("Nonaktif", "Off")
                            : enabled
                              ? t("Aktif", "On")
                              : t("Menunggu jaringan", "Waiting for network")
                    }}
                </span>
                <button
                    v-if="olt.editable"
                    type="button"
                    role="switch"
                    :aria-checked="olt.enabled"
                    :aria-label="'Polling ' + olt.name"
                    :disabled="busy"
                    @click="toggle(olt)"
                >
                    <span aria-hidden="true"></span>
                </button>
            </div>
        </div>
    </section>
</template>
<style scoped>
.work-switch {
    gap: 6px;
}
.work-switch p {
    margin: 0;
}
.targets {
    margin-top: 10px;
    max-height: min(42vh, 380px);
    overflow: auto;
}
.targets h3 {
    font-size: 14px;
    margin: 0 0 8px;
}
.target {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 9px 4px;
    border-top: 1px solid var(--line);
}
.target > div {
    min-width: 0;
    flex: 1;
}
.target small {
    display: block;
}
.target button {
    display: flex;
    justify-content: center;
    min-width: 48px;
    padding: 0;
    border: 0;
    background: transparent;
}
.target button span {
    display: flex;
    align-items: center;
    width: 42px;
    height: 24px;
    padding: 3px;
    border-radius: 16px;
    background: #687685;
}
.target button span::before {
    content: "";
    width: 18px;
    height: 18px;
    border-radius: 50%;
    background: white;
}
.target button[aria-checked="true"] span {
    background: #08796e;
    justify-content: flex-end;
}
.target button:hover span {
    box-shadow: 0 0 0 3px var(--soft);
}
</style>
