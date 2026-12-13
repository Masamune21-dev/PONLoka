<script setup lang="ts">
import { wibStamp } from "./time";
import { notify, confirmAction } from "./feedback";
import { computed, ref } from "vue";
import { router } from "@inertiajs/vue3";
export type Connection = {
    uplinks?: {
        name: string;
        link: string;
        admin: string;
        speed: number | null;
    }[];
    uplinks_at?: string | null;
    catalog?: import("./ServiceProfiles.vue").Profile[];
    catalog_at?: string | null;
    discovery: import("./UnconfiguredOnus.vue").Candidate[];
    discovery_read_at: string | null;
    discovery_ok: boolean;
    cards: import("./OltCards.vue").Card[];
    cards_read_at: string | null;
    conflicts?: string[][];
    has_write?: boolean;
    access_check?: {
        cli_status: string;
        write_status: string;
        checked_at: string;
    } | null;
    cli_transport?: "ssh" | "telnet" | null;
    cli_port?: number | null;
    ip?: string;
    port?: number;
    paused: boolean;
    pending: boolean;
    error: string | null;
    sys_name: string | null;
    sys_object_id: string | null;
    uptime: string | null;
    sys_descr: string | null;
    last_attempt_at: string | null;
};
const p = defineProps<{
    connection: Connection;
    url: string;
    en: boolean;
    editable: boolean;
    pollingEnabled: boolean;
}>();
const t = (id: string, en: string) => (p.en ? en : id);
const busy = ref(false);
async function send(action: string) {
    if (busy.value) return;
    if (
        action === "pause" &&
        !(await confirmAction(
            t("Matikan polling OLT ini?", "Turn off polling for this OLT?"),
            t(
                "Polling otomatis dan pembaruan status ONU akan berhenti untuk ",
                "Automatic polling and ONU updates will stop for ",
            ) +
                (p.connection.sys_name || p.connection.ip) +
                ".",
            t("Matikan polling", "Turn off polling"),
            p.en,
        ))
    )
        return;
    busy.value = true;
    router.post(
        p.url + "/poll",
        { action },
        {
            preserveScroll: true,
            onSuccess: () =>
                notify(
                    action === "refresh"
                        ? t(
                              "Pembacaan SNMP masuk antrean.",
                              "SNMP read queued.",
                          )
                        : action === "pause"
                          ? t("Pemantauan dijeda.", "Monitoring paused.")
                          : t("Pemantauan dilanjutkan.", "Monitoring resumed."),
                ),
            onError: () =>
                notify(
                    t(
                        "Jadwal pemantauan gagal diperbarui.",
                        "Unable to update monitoring.",
                    ),
                    "error",
                ),
            onFinish: () => (busy.value = false),
        },
    );
}
const checking = ref(false);
const fault = ref("");
const check = computed(() => p.connection.access_check);
const cliResult = computed(() => {
    switch (check.value?.cli_status) {
        case "authenticated":
            return t(
                "Login berhasil · sesi ditutup",
                "Login succeeded · session closed",
            );
        case "rejected":
            return t(
                "Login ditolak. Periksa akun CLI.",
                "Login rejected. Check the CLI account.",
            );
        case "unreachable":
            return t("Port tidak terjangkau", "Port unreachable");
        case "unverified":
            return t(
                "Tunggu identifikasi OLT melalui SNMP",
                "Waiting for SNMP identification",
            );
        case "not_allowed":
            return t(
                "Alamat atau port belum diizinkan",
                "Endpoint not authorized",
            );
        case "invalid_profile":
            return t("Profil tidak dapat dibaca", "Cannot read profile");
        case "unconfirmed":
            return t("Login belum terkonfirmasi", "Login unconfirmed");
        default:
            return p.connection.cli_transport === "ssh"
                ? t("Uji SSH belum tersedia", "SSH test unavailable")
                : t("Belum diuji", "Not tested");
    }
});
async function verify() {
    if (checking.value) return;
    if (
        p.connection.cli_transport === "telnet" &&
        !(await confirmAction(
            t("Uji akses CLI?", "Test CLI access?"),
            t(
                "Telnet mengirim kredensial tanpa enkripsi. Uji satu kali login ke ",
                "Telnet sends credentials in clear text. Test one login to ",
            ) +
                p.connection.ip +
                ":" +
                p.connection.cli_port +
                "?",
            t("Uji akses", "Test access"),
            p.en,
        ))
    )
        return;
    checking.value = true;
    fault.value = "";
    router.post(
        p.url + "/access-check",
        { confirm: true },
        {
            preserveScroll: true,
            onSuccess: () => {
                const checked = check.value;
                if (p.connection.cli_transport === "telnet")
                    notify(
                        cliResult.value,
                        checked?.cli_status === "authenticated"
                            ? "success"
                            : "error",
                    );
                else
                    notify(
                        t(
                            "Pemeriksaan selesai. Lihat hasil akses perangkat.",
                            "Check complete. See device access results.",
                        ),
                        "info",
                    );
            },
            onError: (errors) => {
                fault.value =
                    errors.access_check === "cooldown"
                        ? t(
                              "Tunggu satu menit sejak uji terakhir.",
                              "Wait one minute after the last check.",
                          )
                        : t("Pemeriksaan gagal.", "Check failed.");
            },
            onFinish: () => {
                checking.value = false;
            },
        },
    );
}
const status = computed(() => {
    const c = p.connection;
    if (!p.pollingEnabled)
        return t("Polling jaringan nonaktif", "Network polling off");
    if (c.paused) return t("Pemantauan dijeda", "Monitoring paused");
    if (c.pending)
        return t("Menunggu hasil pembacaan SNMP…", "Waiting for SNMP results…");
    switch (c.error) {
        case "NOT_ALLOWED":
            return t(
                "Izin alamat SNMP dicabut.",
                "Endpoint authorization revoked.",
            );
        case "DEVICE_MISMATCH":
        case "MODEL_MISMATCH":
            return t(
                "Identitas atau model OLT tidak cocok.",
                "OLT identity or model mismatch.",
            );
        case "INCOMPLETE_READ":
            return t(
                "Data PON atau ONU belum lengkap. Data sebelumnya dipertahankan.",
                "Incomplete PON or ONU data. Previous data retained.",
            );
        case "PORT_CONFLICT":
        case "IDENTITY_CONFLICT":
            return t(
                "Periksa perubahan port atau nomor seri ONU.",
                "Check port or ONU serial changes.",
            );
        case "SNMP_READ_FAILED":
            return t(
                "Gagal membaca OLT. Periksa jaringan, port, dan community.",
                "Read failed. Check connectivity, port and community.",
            );
        default:
            return c.error
                ? t("Pemeriksaan gagal", "Check failed") + " · " + c.error
                : c.conflicts?.length
                  ? t("Sebagian data ONU berhasil dibaca", "Partial ONU import")
                  : c.last_attempt_at
                    ? t("Pembacaan terakhir berhasil", "Last read succeeded")
                    : t("Belum diperiksa", "Not checked yet");
    }
});
</script>
<template>
    <section class="panel snmp">
        <div class="poll-info">
            <h2>{{ t("Pemantauan", "Monitoring") }}</h2>
            <p
                role="status"
                :class="{
                    bad:
                        pollingEnabled &&
                        connection.error &&
                        !connection.pending &&
                        !connection.paused,
                }"
            >
                {{ status }}
            </p>
            <details v-if="connection.conflicts?.length" class="conflicts">
                <summary class="warn">
                    {{ connection.conflicts.flat().length }}
                    {{
                        t(
                            "entri ONU dipisahkan karena nomor seri ganda",
                            "ONU entries excluded due to duplicate serials",
                        )
                    }}
                </summary>
                <small>{{
                    t(
                        "Setiap baris menunjukkan alamat slot/port/ONU dengan nomor seri yang sama.",
                        "Each line groups slot/port/ONU addresses sharing a serial.",
                    )
                }}</small>
                <p v-for="group in connection.conflicts" :key="group[0]">
                    {{ group.join(" ↔ ") }}
                </p>
            </details>
        </div>
        <div v-if="pollingEnabled && editable && connection.ip" class="actions">
            <button
                :disabled="busy"
                @click="send(connection.paused ? 'resume' : 'pause')"
            >
                {{
                    connection.paused
                        ? t("Aktifkan polling", "Turn on polling")
                        : t("Matikan polling", "Turn off polling")
                }}
            </button>
            <button
                v-if="!connection.paused"
                class="primary"
                :disabled="busy || connection.pending"
                @click="send('refresh')"
            >
                {{ t("Baca sekarang", "Read now") }}
            </button>
        </div>
        <details
            class="access"
            v-if="
                editable &&
                connection.ip &&
                (connection.has_write || connection.cli_transport)
            "
        >
            <summary>
                {{ t("Akses perangkat", "Device access") }}
                <span>{{
                    [
                        connection.cli_transport?.toUpperCase(),
                        connection.has_write ? "SNMP Write" : "",
                    ]
                        .filter(Boolean)
                        .join(" · ")
                }}</span>
            </summary>
            <div class="access-head">
                <div>
                    <small v-if="check"
                        >{{ t("Terakhir diperiksa", "Last checked") }} ·
                        {{ wibStamp(check.checked_at, en) }}</small
                    >
                </div>
                <button
                    v-if="
                        connection.cli_transport === 'telnet' ||
                        connection.has_write
                    "
                    class="check-access"
                    @click="verify"
                    :disabled="checking || busy"
                >
                    {{
                        checking
                            ? t("Memeriksa…", "Checking…")
                            : connection.cli_transport === "telnet"
                              ? t("Uji akses", "Check access")
                              : t("Periksa profil", "Check profile")
                    }}
                </button>
            </div>
            <div class="access-grid">
                <div v-if="connection.cli_transport">
                    <strong
                        >{{ connection.cli_transport.toUpperCase() }} · TCP
                        {{ connection.cli_port }}</strong
                    >
                    <p
                        :class="{
                            online: check?.cli_status === 'authenticated',
                            bad:
                                check &&
                                !['authenticated', 'unsupported'].includes(
                                    check.cli_status,
                                ),
                        }"
                    >
                        {{ cliResult }}
                    </p>
                    <small v-if="connection.cli_transport === 'telnet'">{{
                        t(
                            "Satu kali login tanpa perintah CLI.",
                            "One login without CLI commands.",
                        )
                    }}</small>
                </div>
                <div v-if="connection.has_write">
                    <strong>SNMP Write</strong>
                    <p
                        :class="{
                            bad: check?.write_status === 'invalid_profile',
                        }"
                    >
                        {{
                            check?.write_status === "stored"
                                ? t(
                                      "Profil dapat didekripsi",
                                      "Profile decrypts successfully",
                                  )
                                : check?.write_status === "invalid_profile"
                                  ? t(
                                        "Profil tidak dapat dibaca",
                                        "Cannot read profile",
                                    )
                                  : t("Profil tersimpan", "Profile saved")
                        }}
                    </p>
                    <small>{{
                        t(
                            "Izin tulis belum diuji. SNMP SET tidak dikirim.",
                            "Write permission untested. No SNMP SET sent.",
                        )
                    }}</small>
                </div>
            </div>
            <p v-if="fault" role="alert" class="bad">{{ fault }}</p>
        </details>
    </section>
</template>
<style scoped>
.access summary {
    cursor: pointer;
    font-weight: 600;
    color: var(--accent);
}
.access summary span {
    font-size: 13px;
    color: var(--muted);
    margin-left: 8px;
    font-weight: 400;
}
.access-head {
    margin-top: 10px;
}
.snmp p {
    padding: 0;
}
.poll-info {
    display: flex;
    align-items: center;
    gap: 8px 16px;
    flex-wrap: wrap;
    flex: 1 1 430px;
    min-width: 0;
}
.poll-info p {
    margin: 0;
}
.poll-info details {
    width: 100%;
}
.access {
    width: 100%;
    border-top: 1px solid var(--line);
    margin-top: 4px;
    padding-top: 12px;
}
.access-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    flex-wrap: wrap;
}
.access-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 250px), 1fr));
    gap: var(--card-gap);
    margin-top: var(--card-gap);
}
.access-grid > div {
    border: 1px solid var(--line);
    border-radius: 10px;
    padding: 14px;
}
.access-grid small,
.access-head small {
    display: block;
    margin-top: 6px;
}
.snmp,
.actions {
    display: flex;
    align-items: center;
    gap: 10px;
    flex-wrap: wrap;
}
.snmp {
    justify-content: space-between;
    padding: 14px 18px;
    overflow-wrap: anywhere;
}
p {
    margin-top: 7px;
}
.conflicts {
    font-size: 13px;
}
.conflicts summary {
    cursor: pointer;
    font-weight: 600;
}
small {
    color: var(--muted);
}
</style>
