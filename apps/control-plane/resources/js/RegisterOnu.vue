<script setup lang="ts">
import {
    UserPlus,
    Terminal,
    Copy,
    Cable,
    ListChecks,
    Network,
    ClipboardCheck,
} from "@lucide/vue";
import axios from "axios";
import { notify } from "./feedback";
import AdvancedOnu from "./AdvancedOnu.vue";
import { newConfig, payload, problem, wanIp } from "./advancedOnu";
import { ref, computed, watch, reactive } from "vue";
import { Link, router } from "@inertiajs/vue3";
import { useProvision } from "./provision";
import type { Connection } from "./OltStatus.vue";
import type { Port } from "./PonPorts.vue";
export type Registration = {
    used: Record<string, number[]>;
    source: null | {
        id: string;
        name: string;
        serial: string;
        slot: number;
        port: number;
        onu_index: number;
    };
};
const p = defineProps<{
    url: string;
    en: boolean;
    connection: Connection;
    ports: Port[];
    registration: Registration;
}>();
const t = (a: string, b: string) => (p.en ? b : a);
const { busy, run } = useProvision(p.url, p.en);
const query = new URLSearchParams(location.search);
const src = p.registration.source;
const path = (o: { slot: number; port: number }) => o.slot + "/" + o.port;
const choices = computed(() =>
    p.ports.filter((o) => !src || path(o) !== path(src)),
);
const dest = ref(
    choices.value.find((o) => path(o) === query.get("pon"))?.id ?? "",
);
const port = computed(() => choices.value.find((o) => o.id === dest.value));
const free = computed(() =>
    port.value
        ? Array.from({ length: 128 }, (_, i) => i + 1).filter(
              (n) => !p.registration.used[path(port.value!)]?.includes(n),
          )
        : [],
);
const index = ref<number>();
watch(
    free,
    (list) => {
        if (!index.value || !list.includes(index.value)) index.value = list[0];
    },
    { immediate: true },
);
const adv = ref(false),
    serial = ref(src?.serial ?? query.get("serial") ?? ""),
    name = ref(""),
    description = ref(""),
    type = ref("");
const simple = reactive({ service: "Internet", vlan: "", tcont: "" });
const advanced = reactive(newConfig());
const wan = ref("bridge"),
    vlan_profile = ref(""),
    username = ref(""),
    password = ref(""),
    ip_profile = ref(""),
    ip = ref(""),
    mask = ref("");
const profiles = (k: string) =>
    (p.connection.catalog ?? []).filter((o) => o.kind === k);
const preview = ref("");
let initialized = false;
watch(adv, (active) => {
    if (!active || initialized) return;
    initialized = true;
    advanced.tconts[0].profile = simple.tcont;
    advanced.service_ports[0].vlan = simple.vlan;
    advanced.service_ports[0].user_vlan = simple.vlan;
    advanced.services[0].vlan = simple.vlan;
    if (wan.value !== "bridge") {
        const item = wanIp(1);
        const bits = mask.value
            .split(".")
            .map((part) => Number(part).toString(2).padStart(8, "0"))
            .join("");
        Object.assign(item, {
            mode: wan.value,
            vlan_profile: vlan_profile.value,
            pppoe_username: username.value,
            pppoe_password: password.value,
            ip_profile: ip_profile.value,
            static_ip: ip.value,
            static_mask_length:
                /^1+0*$/.test(bits) && bits.length === 32
                    ? bits.indexOf("0") === -1
                        ? 32
                        : bits.indexOf("0")
                    : 24,
        });
        advanced.wan_ips.push(item);
    }
});
const form = ref<HTMLFormElement>();
const previewHint = ref("");
async function copyPreview() {
    try {
        await navigator.clipboard.writeText(preview.value);
        notify(
            t(
                "Pratinjau disalin. Sandi tetap disamarkan.",
                "Preview copied with passwords masked.",
            ),
        );
    } catch {
        notify(
            t(
                "Pilih teks pratinjau dan salin secara manual.",
                "Select and copy the preview manually.",
            ),
            "info",
        );
    }
}
const issue = computed(() => (adv.value ? problem(advanced, p.en) : ""));
const wanLabel = computed(() =>
    adv.value
        ? advanced.wan_ips
              .map((w) => w.id + " · " + w.mode.toUpperCase())
              .join(", ") || "Bridge"
        : wan.value.toUpperCase(),
);
const summary = computed(() =>
    adv.value
        ? advanced.services
              .map(
                  (s) =>
                      s.name +
                      " · GEM " +
                      s.gem +
                      " · " +
                      (s.mode === "transparent"
                          ? "Transparent"
                          : "VLAN " + s.vlan),
              )
              .join("\n") +
          (advanced.tr069 ? "\nTR-069 · " + advanced.acs_url : "") +
          (advanced.remote_ont
              ? "\nRemote ONT · " +
                advanced.remote_ont_mode +
                " · " +
                advanced.remote_ont_protocol
              : "")
        : simple.service + " · " + simple.tcont + " · VLAN " + simple.vlan,
);
const blocked = computed(
    () =>
        busy.value ||
        !index.value ||
        p.connection.cli_transport !== "telnet" ||
        !!issue.value,
);
watch(
    [adv, index, dest, advanced, name, serial, description, type],
    (_, __, cleanup) => {
        preview.value = "";
        previewHint.value = "";
        if (!adv.value || src || blocked.value) return;
        const controller = new AbortController();
        const timer = setTimeout(async () => {
            // Wait for dependent selects and conditional fields to finish rendering.
            if (blocked.value || !form.value?.checkValidity()) return;
            previewHint.value = t(
                "Menyiapkan pratinjau…",
                "Preparing preview…",
            );
            try {
                const { data } = await axios.post(
                    p.url + "/registration-preview",
                    {
                        serial: serial.value.toUpperCase(),
                        port_id: dest.value,
                        index: index.value,
                        name: name.value,
                        type: type.value,
                        description: description.value,
                        advanced: payload(advanced, true),
                    },
                    { signal: controller.signal, timeout: 10000 },
                );
                if (!controller.signal.aborted) {
                    preview.value = data.preview;
                    previewHint.value = "";
                }
            } catch (e) {
                if (controller.signal.aborted) return;
                const res = axios.isAxiosError(e) ? e.response : undefined;
                previewHint.value =
                    res?.status === 422
                        ? String(
                              Object.values(res.data.errors ?? {})[0] ??
                                  res.data.message,
                          )
                        : res?.status === 409
                          ? t(
                                "ID tujuan sudah digunakan.",
                                "Destination ID already in use.",
                            )
                          : t(
                                "Pratinjau otomatis belum tersedia. Coba tombol Pratinjau CLI.",
                                "Automatic preview unavailable. Try CLI preview.",
                            );
            }
        }, 850);
        cleanup(() => {
            clearTimeout(timer);
            controller.abort();
        });
    },
    { deep: true, flush: "post" },
);
async function submit(event: Event) {
    if (blocked.value || !port.value || !index.value) return;
    const address = path(port.value) + ":" + index.value;
    const data = {
        serial: serial.value.toUpperCase(),
        port_id: dest.value,
        index: index.value,
    };
    const fields = src
        ? { ...data, source: src.id }
        : adv.value
          ? {
                ...data,
                name: name.value,
                description: description.value,
                type: type.value,
                advanced: payload(advanced),
            }
          : {
                ...data,
                name: name.value,
                description: "",
                type: type.value,
                services: [simple],
                wan: wan.value,
                ...(wan.value === "bridge"
                    ? {}
                    : { vlan_profile: vlan_profile.value }),
                ...(wan.value === "pppoe"
                    ? { username: username.value, password: password.value }
                    : {}),
                ...(wan.value === "static"
                    ? {
                          ip_profile: ip_profile.value,
                          ip: ip.value,
                          mask: mask.value,
                      }
                    : {}),
            };
    if (!src && (event as SubmitEvent).submitter?.id === "preview") {
        preview.value = "";
        const result = await run("preview", fields, "", "");
        if (index.value === data.index && dest.value === data.port_id)
            preview.value = result?.preview ?? "";
        return;
    }
    const ok = await run(
        src ? "copy" : "register",
        fields,
        src
            ? t("Salin konfigurasi ONU?", "Copy ONU configuration?")
            : t("Register ONU?", "Register ONU?"),
        p.connection.ip +
            " · " +
            data.serial +
            " → PON " +
            address +
            "\n" +
            (src
                ? t(
                      "Sumber tetap terdaftar. Periksa tujuan sebelum melepas sumber.",
                      "Source stays registered. Check the target before removing the source.",
                  )
                : name.value +
                  " · " +
                  type.value +
                  " · " +
                  wanLabel.value +
                  "\n" +
                  summary.value),
    );
    if (ok) {
        password.value = "";
        advanced.acs_password = "";
        advanced.wan_ips.forEach((w) => (w.pppoe_password = ""));
        router.visit(p.url + "/ports/" + dest.value);
    }
}
</script>
<template>
    <form
        ref="form"
        class="registration"
        @submit.prevent="submit"
        @input="preview = ''"
    >
        <fieldset class="fields" :disabled="busy">
            <section class="panel block-fields">
                <div class="section-top">
                    <h2>
                        <Cable />{{
                            src
                                ? t("Port tujuan", "Target port")
                                : t("Identitas ONU", "ONU identity")
                        }}
                    </h2>
                    <div
                        v-if="!src"
                        class="modes"
                        role="group"
                        :aria-label="t('Mode registrasi', 'Registration mode')"
                    >
                        <button
                            type="button"
                            :aria-pressed="!adv"
                            @click="adv = false"
                        >
                            Simple
                        </button>
                        <button
                            type="button"
                            :aria-pressed="adv"
                            @click="adv = true"
                        >
                            {{ t("Lanjutan", "Advanced") }}
                        </button>
                    </div>
                </div>
                <p v-if="src">
                    {{ src.name }} · PON {{ path(src) }}:{{ src.onu_index }} ·
                    {{ src.serial }}<br />{{
                        t(
                            "Konfigurasi dibaca dari OLT. Selama kedua port melaporkan seri ini, NMS menghitung ONU satu kali di port asal.",
                            "Configuration is read from the OLT. While both ports report the serial, only the source counts.",
                        )
                    }}
                </p>
                <div class="work-grid identity-grid">
                    <label
                        >{{ t("Port tujuan", "Target port")
                        }}<select required v-model="dest">
                            <option value="" disabled>
                                {{ t("Pilih PON", "Select PON") }}
                            </option>
                            <option
                                v-for="o in choices"
                                :key="o.id"
                                :value="o.id"
                            >
                                PON {{ path(o) }} ·
                                {{ o.description || o.total + " ONU" }}
                            </option>
                        </select></label
                    >
                    <label
                        >ONU ID<select
                            v-model="index"
                            required
                            :disabled="!free.length"
                        >
                            <option
                                v-if="!free.length"
                                :value="undefined"
                                disabled
                            >
                                {{
                                    port
                                        ? t("Penuh", "Full")
                                        : t("Otomatis", "Auto")
                                }}
                            </option>
                            <option v-for="n in free" :key="n" :value="n">
                                {{ n }}
                            </option></select
                        ><small v-if="port && !free.length">{{
                            t("Port penuh", "Port full")
                        }}</small></label
                    >
                    <label
                        >{{ t("Nomor seri", "Serial")
                        }}<input
                            required
                            :readonly="!!src"
                            v-model.trim="serial"
                            pattern="[a-zA-Z0-9]{12,16}"
                            maxlength="16"
                    /></label>
                    <template v-if="!src">
                        <label
                            >{{ t("Nama pelanggan", "Customer name")
                            }}<input
                                required
                                v-model.trim="name"
                                maxlength="64"
                        /></label>
                        <label
                            >{{ t("Tipe ONU", "ONU type")
                            }}<input required v-model.trim="type" list="ONU"
                        /></label>
                        <label v-if="adv" class="full"
                            >{{
                                t(
                                    "Deskripsi (opsional)",
                                    "Description (optional)",
                                )
                            }}<input v-model.trim="description" maxlength="100"
                        /></label>
                    </template>
                </div>
                <small v-if="port && free.length" class="hint"
                    >{{ free.length }}
                    {{ t("ID tersedia di PON", "IDs available on PON") }}
                    {{ path(port) }}.
                    {{
                        t(
                            "ID kosong dipilih otomatis dan bisa diubah.",
                            "A free ID is selected automatically. You can change it.",
                        )
                    }}</small
                >
            </section>
            <datalist
                v-for="k in ['ONU', 'VLAN', 'T-CONT', 'Traffic', 'IP']"
                :key="k"
                :id="k"
            >
                <option
                    v-for="o in profiles(k)"
                    :key="o.name"
                    :value="o.name"
                />
            </datalist>
            <AdvancedOnu
                v-if="!src && adv"
                :config="advanced"
                :en="en"
                :url="url"
            />
            <section v-if="!src && !adv" class="panel block-fields">
                <div class="section-top">
                    <h2><Network />{{ t("Koneksi WAN", "WAN connection") }}</h2>
                </div>
                <div
                    class="work-grid"
                    :class="{ 'bridge-only': wan === 'bridge' }"
                >
                    <label
                        >{{ t("Mode WAN", "WAN mode")
                        }}<select v-model="wan">
                            <option
                                v-for="w in [
                                    'bridge',
                                    'dhcp',
                                    'pppoe',
                                    'static',
                                ]"
                                :key="w"
                                :value="w"
                            >
                                {{ w.toUpperCase() }}
                            </option>
                        </select></label
                    >
                    <label v-if="wan !== 'bridge'"
                        >{{
                            t(
                                "Profil VLAN (opsional)",
                                "VLAN profile (optional)",
                            )
                        }}<input list="VLAN" v-model.trim="vlan_profile"
                    /></label>
                    <template v-if="wan === 'pppoe'"
                        ><label
                            >Username PPPoE<input
                                required
                                autocomplete="off"
                                v-model.trim="username" /></label
                        ><label
                            >Password PPPoE<input
                                required
                                type="password"
                                autocomplete="new-password"
                                v-model="password" /></label
                    ></template>
                    <template v-if="wan === 'static'"
                        ><label
                            >IP profile<input
                                list="IP"
                                required
                                v-model.trim="ip_profile" /></label
                        ><label>IPv4<input required v-model.trim="ip" /></label
                        ><label
                            >Netmask<input
                                required
                                v-model.trim="mask" /></label
                    ></template>
                </div>
            </section>
            <section v-if="!src && !adv" class="panel block-fields">
                <div class="section-top">
                    <h2><ListChecks />{{ t("Layanan", "Services") }}</h2>
                    <Link :href="url + '/profiles'" class="inline-action">{{
                        t("Profil layanan", "Service profiles")
                    }}</Link>
                </div>
                <div class="work-grid">
                    <label
                        >T-CONT<input
                            required
                            list="T-CONT"
                            v-model.trim="simple.tcont"
                    /></label>
                    <label
                        >VLAN<input
                            required
                            type="number"
                            min="1"
                            max="4094"
                            v-model="simple.vlan"
                    /></label>
                </div>
            </section>
        </fieldset>
        <div class="review panel">
            <h2>
                <ClipboardCheck />{{
                    src
                        ? t("Ringkasan salinan", "Copy summary")
                        : t("Ringkasan registrasi", "Registration summary")
                }}
            </h2>
            <dl>
                <div>
                    <dt>OLT</dt>
                    <dd>{{ connection.ip }}</dd>
                </div>
                <div>
                    <dt>{{ t("Tujuan", "Destination") }}</dt>
                    <dd>
                        {{ port ? "PON " + path(port) : "—"
                        }}<template v-if="index"> · ID {{ index }}</template>
                    </dd>
                </div>
                <div>
                    <dt>{{ t("Nomor seri", "Serial") }}</dt>
                    <dd>{{ serial.toUpperCase() || "—" }}</dd>
                </div>
                <template v-if="!src">
                    <div>
                        <dt>{{ t("Pelanggan", "Customer") }}</dt>
                        <dd>{{ name || "—" }}</dd>
                    </div>
                    <div>
                        <dt>{{ t("Tipe ONU", "ONU type") }}</dt>
                        <dd>{{ type || "—" }}</dd>
                    </div>
                    <div>
                        <dt>WAN</dt>
                        <dd>{{ wanLabel }}</dd>
                    </div>
                    <template v-if="adv">
                        <div>
                            <dt>T-CONT · GEM</dt>
                            <dd>
                                {{ advanced.tconts.length }} ·
                                {{ advanced.gemports.length }}
                            </dd>
                        </div>
                        <div
                            v-for="(r, i) in advanced.service_ports"
                            :key="'port' + i"
                        >
                            <dt>VPort {{ r.vport }}</dt>
                            <dd>
                                User VLAN {{ r.user_vlan || "—" }} · VLAN
                                {{ r.vlan || "—" }}
                            </dd>
                        </div>
                        <div v-for="(r, i) in advanced.services" :key="i">
                            <dt>{{ r.name }}</dt>
                            <dd>
                                GEM {{ r.gem }} ·
                                {{
                                    r.mode === "transparent"
                                        ? "Transparent"
                                        : "VLAN " + (r.vlan || "—")
                                }}
                            </dd>
                        </div>
                        <div v-if="advanced.vlan_ports.length">
                            <dt>UNI VLAN</dt>
                            <dd>{{ advanced.vlan_ports.length }}</dd>
                        </div>
                        <div v-if="advanced.tr069">
                            <dt>TR-069</dt>
                            <dd>{{ advanced.acs_url }}</dd>
                        </div>
                        <div v-if="advanced.remote_ont">
                            <dt>Remote ONT</dt>
                            <dd>
                                {{ advanced.remote_ont_mode }} ·
                                {{ advanced.remote_ont_protocol }}
                            </dd>
                        </div>
                    </template>
                    <div v-else>
                        <dt>Internet</dt>
                        <dd>
                            {{
                                [
                                    simple.vlan ? "VLAN " + simple.vlan : "",
                                    simple.tcont,
                                ]
                                    .filter(Boolean)
                                    .join(" · ") || "—"
                            }}
                        </dd>
                    </div>
                </template>
            </dl>
            <p v-if="issue" role="alert">{{ issue }}</p>
            <p v-if="!choices.length" class="warn">
                {{
                    t(
                        "Tidak ada port tujuan yang tersedia.",
                        "No destination ports available.",
                    )
                }}
            </p>
            <p v-if="connection.cli_transport !== 'telnet'">
                {{
                    t(
                        "Atur Telnet di Edit OLT untuk melanjutkan.",
                        "Configure Telnet in Edit OLT to continue.",
                    )
                }}
            </p>

            <div class="work-actions">
                <button id="preview" v-if="!src" :disabled="blocked">
                    <Terminal aria-hidden="true" />{{
                        t("Pratinjau CLI", "CLI preview")
                    }}
                </button>
                <button class="primary" :disabled="blocked">
                    <Copy v-if="src" aria-hidden="true" /><UserPlus
                        v-else
                        aria-hidden="true"
                    />{{
                        src
                            ? t("Salin ke port tujuan", "Copy to port")
                            : "Register ONU"
                    }}</button
                ><Link
                    :href="url + (src ? '/ports' : '/unconfigured')"
                    class="inline-action"
                    >{{ t("Batal", "Cancel") }}</Link
                >
            </div>
            <small role="status" v-if="adv && !preview && !issue">{{
                previewHint ||
                t(
                    "Pratinjau CLI muncul otomatis setelah kolom wajib lengkap.",
                    "CLI preview appears when all required fields are filled.",
                )
            }}</small>
            <div v-if="preview" class="preview">
                <div class="section-top">
                    <strong>{{
                        t("Pratinjau CLI", "CLI preview")
                    }}</strong><button type="button" @click="copyPreview">
                        <Copy />{{ t("Salin", "Copy") }}
                    </button>
                </div>
                <pre class="command-preview">{{ preview }}</pre>
            </div>
        </div>
    </form>
</template>
<style scoped>
.registration,
.fields,
.block-fields,
.review {
    display: grid;
    gap: var(--card-gap);
    min-width: 0;
    align-content: start;
}
.registration {
    grid-template-columns: minmax(0, 1fr) minmax(290px, 31%);
    align-items: start;
}
.fields,
.block-fields,
.review {
    grid-template-columns: minmax(0, 1fr);
}
.block-fields,
.review {
    padding: 18px;
}
.section-top,
.modes,
.review dl div {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
}
.section-top {
    flex-wrap: wrap;
}
h2 svg {
    color: var(--accent);
}
.modes {
    gap: 2px;
    border-radius: 10px;
    padding: 3px;
    background: var(--alt);
}
.modes button {
    scroll-margin-block: 100px;
    padding: 5px 12px;
    border-radius: 7px;
    font-size: 13px;
    border: 1px solid transparent;
    background: transparent;
    color: var(--muted);
    min-height: 32px;
}
.modes button[aria-pressed="true"] {
    background: var(--paper);
    color: var(--accent);
    border-color: var(--line);
}
.work-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
    align-items: start;
}
.work-grid.bridge-only {
    grid-template-columns: 1fr;
}
.identity-grid {
    grid-template-columns: repeat(6, minmax(0, 1fr));
}
.identity-grid label {
    grid-column: span 2;
}
.identity-grid label:nth-child(4),
.identity-grid label:nth-child(5) {
    grid-column: span 3;
}
.identity-grid label.full {
    grid-column: 1/-1;
}
.work-grid input,
.work-grid select {
    max-width: 100%;
    min-width: 0;
}
.work-grid input[readonly] {
    background: var(--alt);
}
.work-grid input[maxlength="16"] {
    text-transform: uppercase;
}
.hint,
.block-fields p,
.review dt {
    color: var(--muted);
    font-weight: 400;
}
.block-fields p,
.review p {
    padding: 0;
    margin: 0;
    overflow-wrap: anywhere;
}
.work-grid small {
    color: var(--red);
}
.review {
    position: sticky;
    top: 86px;
    overflow: auto;
    max-height: calc(100dvh - 102px);
}
.review dt,
.review dd {
    border: none;
    padding: 0;
    min-width: 0;
}
.review dt {
    max-width: 45%;
}
.review dl {
    display: block;
    border-block: 1px solid var(--line);
    padding: 8px 0;
}
.review dl div {
    align-items: start;
    padding-block: 6px;
    font-size: 13px;
    overflow-wrap: anywhere;
}
.review dd {
    font-weight: 600;
    text-align: right;
    margin: 0;
}
.review .work-actions {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    justify-items: stretch;
}
.review .primary {
    grid-row: 1;
}
.review .inline-action {
    justify-self: center;
}
.review button:disabled {
    color: var(--muted);
    background: var(--alt);
    border-color: var(--line);
    cursor: not-allowed;
}
.command-preview {
    margin-top: 8px;
    padding: 12px;
    font-size: 12px;
}
@media (max-width: 1220px) {
    .identity-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
    .identity-grid label:nth-child(n) {
        grid-column: auto;
    }
    .identity-grid label:nth-child(3),
    .identity-grid label.full {
        grid-column: 1/-1;
    }
}
@media (max-width: 960px) {
    .registration {
        grid-template-columns: minmax(0, 1fr);
    }
    .review {
        position: static;
        max-height: none;
    }
}
@media (max-width: 760px) {
    .block-fields,
    .review {
        padding: 14px;
    }
    .modes button {
        min-height: 40px;
    }
}
@media (max-width: 540px) {
    .work-grid {
        grid-template-columns: minmax(0, 1fr);
    }
    .modes {
        width: 100%;
    }
    .modes button {
        flex: 1;
    }
}
</style>
