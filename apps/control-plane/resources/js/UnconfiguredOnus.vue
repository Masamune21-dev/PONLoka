<script setup lang="ts">
import { wibStamp } from "./time";
import { computed, ref } from "vue";
import { Link } from "@inertiajs/vue3";
import { Radio, UserPlus, LockKeyhole } from "@lucide/vue";
import type { Port } from "./PonPorts.vue";
import type { Connection } from "./OltStatus.vue";
export type Candidate = {
    slot: number;
    port: number;
    serial: string;
    first_seen: string;
    registered: boolean;
    duplicate: boolean;
};
const p = defineProps<{
    register: string;
    connection: Connection;
    ports: Port[];
    root: string;
    en: boolean;
    stale: boolean;
}>();
const t = (id: string, en: string) => (p.en ? en : id);
const q = ref("");
const path = (o: Candidate) => o.slot + "/" + o.port;
const links = computed(
    () =>
        new Map(
            p.ports.map((o) => [
                o.slot + "/" + o.port,
                p.root + "/" + o.id + "/onus",
            ]),
        ),
);
const status = ref("");
const needsReview = (o: Candidate) => o.registered || o.duplicate;
const registerLabel = (o: Candidate) =>
    "Register ONU " + o.serial + " · PON " + path(o);
const restriction = (o: Candidate) =>
    p.stale || !p.connection.discovery_ok
        ? t("Tunggu hasil pemindaian terbaru", "Wait for a fresh scan")
        : o.registered
          ? t("Seri sudah terdaftar", "Serial already registered")
          : t(
                "Periksa seri ganda sebelum registrasi",
                "Review duplicate serial before registration",
            );
const review = computed(
    () => p.connection.discovery.filter(needsReview).length,
);
const fresh = computed(() => p.connection.discovery.length - review.value);
const filtered = computed(() =>
    p.connection.discovery.filter(
        (o) =>
            (!status.value || needsReview(o) === (status.value === "review")) &&
            (o.serial + " PON " + path(o)).includes(
                q.value.trim().toUpperCase(),
            ),
    ),
);
const date = (at: string) => wibStamp(at, p.en);
</script>
<template>
    <section class="panel discovery" id="discovery">
        <div class="section-head">
            <div>
                <h2>
                    <Radio />{{ t("Hasil deteksi OLT", "OLT discovery")
                    }}<span class="total">{{
                        connection.discovery_read_at
                            ? connection.discovery.length
                            : "—"
                    }}</span>
                </h2>
                <small v-if="connection.discovery_read_at"
                    >{{ t("Pemindaian terakhir", "Last scan") }} ·
                    {{ date(connection.discovery_read_at) }}</small
                >
            </div>
            <span v-if="!connection.discovery_ok || stale" class="warn">{{
                t("Data belum terkini", "Data unavailable or stale")
            }}</span>
            <Link
                v-if="register"
                class="primary register-action"
                :href="register"
                ><UserPlus />Register ONU</Link
            >
        </div>
        <div class="toolbar">
            <div
                class="choices"
                role="group"
                :aria-label="t('Status deteksi', 'Discovery status')"
            >
                <button
                    v-for="item in [
                        {
                            key: '',
                            label: t('Semua', 'All'),
                            count: connection.discovery.length,
                        },
                        {
                            key: 'new',
                            label: t('Kandidat baru', 'New candidates'),
                            count: fresh,
                        },
                        {
                            key: 'review',
                            label: t('Perlu diperiksa', 'Needs review'),
                            count: review,
                        },
                    ]"
                    :key="item.key"
                    type="button"
                    :aria-pressed="status === item.key"
                    @click="status = item.key"
                >
                    {{ item.label }}
                    <b v-if="connection.discovery_read_at">{{ item.count }}</b>
                </button>
            </div>
            <input
                type="search"
                v-model="q"
                :aria-label="
                    t('Cari ONU belum terdaftar', 'Search unregistered ONUs')
                "
                :placeholder="t('Nomor seri atau PON', 'Serial or PON')"
            />
        </div>
        <table v-if="filtered.length">
            <thead>
                <tr>
                    <th>{{ t("Nomor seri", "Serial") }}</th>
                    <th>PON</th>
                    <th>{{ t("Pertama terdeteksi", "First seen") }}</th>
                    <th>Status</th>
                    <th v-if="register" class="row-actions" scope="col">
                        {{ t("Aksi", "Actions") }}
                    </th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="o in filtered" :key="path(o) + o.serial">
                    <td :data-label="t('Nomor seri', 'Serial')">
                        <code>{{ o.serial }}</code>
                    </td>
                    <td data-label="PON">
                        <Link
                            v-if="links.has(path(o))"
                            :href="links.get(path(o))!"
                            class="inline-action"
                            >PON {{ path(o) }}</Link
                        ><template v-else>{{ path(o) }}</template>
                    </td>
                    <td :data-label="t('Terdeteksi', 'First seen')">
                        {{ date(o.first_seen) }}
                    </td>
                    <td
                        data-label="Status"
                        :class="{ warn: o.registered || o.duplicate }"
                    >
                        {{
                            o.registered
                                ? t(
                                      "Seri sudah ada di OLT",
                                      "Serial exists on OLT",
                                  )
                                : o.duplicate
                                  ? t("Seri di beberapa PON", "Multiple PONs")
                                  : t("Belum terdaftar", "Unregistered")
                        }}
                    </td>
                    <td
                        v-if="register"
                        class="row-actions"
                        :data-label="t('Aksi', 'Actions')"
                    >
                        <Link
                            v-if="
                                connection.discovery_ok &&
                                !needsReview(o) &&
                                !stale
                            "
                            class="action-icon"
                            :title="registerLabel(o)"
                            :aria-label="registerLabel(o)"
                            :href="
                                register +
                                '&pon=' +
                                path(o) +
                                '&serial=' +
                                encodeURIComponent(o.serial)
                            "
                        >
                            <UserPlus aria-hidden="true" />
                        </Link>
                        <span
                            v-else
                            class="action-icon locked"
                            role="img"
                            :aria-label="restriction(o)"
                            :title="restriction(o)"
                            ><LockKeyhole aria-hidden="true"
                        /></span>
                    </td>
                </tr>
            </tbody>
        </table>
        <div v-else class="toolbar">
            {{
                !connection.discovery_read_at
                    ? t("Belum ada hasil pemindaian.", "No scan available.")
                    : q.trim() || status
                      ? t("Tidak ada hasil yang cocok.", "No matches.")
                      : t(
                            "Tidak ada ONU baru pada pemindaian terakhir.",
                            "No new ONUs in the last scan.",
                        )
            }}
        </div>
    </section>
</template>
<style scoped src="./olt-panel.css"></style>

<style scoped>
.register-action {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    min-height: 38px;
    padding: 8px 14px;
    font-weight: 600;
    border-radius: 10px;
}
</style>
