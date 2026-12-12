<script setup lang="ts">
import { ref, onMounted, onUnmounted, computed, watch } from "vue";
import { router, Link } from "@inertiajs/vue3";
import { Search, X, Server, Router, ArrowRight } from "@lucide/vue";
const p = defineProps<{
    tenant: string;
    root: string;
    en: boolean;
    olts: { id: string; name: string; site: string; model: string }[];
}>();
const modal = ref<HTMLDialogElement>();
const term = ref("");
const results = computed(() =>
    p.olts
        .filter((o) =>
            [o.name, o.site, o.model]
                .join(" ")
                .toLowerCase()
                .includes(term.value.trim().toLowerCase()),
        )
        .slice(0, 8),
);
type Match = {
    id: string;
    identity: { name: string | null; serial: string };
    olt: string;
};
const onus = ref<Match[]>([]);
const loading = ref(false);
const failed = ref(false);
watch(term, (value, _, cleanup) => {
    const q = value.trim();
    onus.value = [];
    failed.value = false;
    loading.value = !!q;
    if (!q) return;
    const controller = new AbortController();
    const timer = setTimeout(async () => {
        try {
            const params = new URLSearchParams({ q, limit: "5" });
            const response = await fetch(
                "/api/v2/tenants/" + p.tenant + "/onus?" + params,
                {
                    headers: { Accept: "application/json" },
                    signal: controller.signal,
                },
            );
            if (!response.ok) throw new Error();
            const body = await response.json();
            if (!controller.signal.aborted) onus.value = body.data;
        } catch {
            if (!controller.signal.aborted) failed.value = true;
        } finally {
            if (!controller.signal.aborted) loading.value = false;
        }
    }, 300);
    cleanup(() => {
        clearTimeout(timer);
        controller.abort();
    });
});
function open() {
    term.value = "";
    modal.value?.showModal();
}
function keys(e: KeyboardEvent) {
    if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === "k") {
        e.preventDefault();
        open();
    }
}
onMounted(() => window.addEventListener("keydown", keys));
onUnmounted(() => window.removeEventListener("keydown", keys));
function search() {
    const olt = term.value.trim() ? results.value[0] : undefined;
    router.visit(
        olt
            ? p.root + "/olts/" + olt.id + "/ports"
            : p.root + "/onus?q=" + encodeURIComponent(term.value.trim()),
    );
    modal.value?.close();
}
</script>
<template>
    <button class="quick" @click="open" aria-keyshortcuts="Control+k">
        <Search /><span>{{
            en
                ? "Search OLT, site, name or ONU serial"
                : "Cari OLT, lokasi, nama atau seri ONU"
        }}</span
        ><kbd>Ctrl K</kbd>
    </button>
    <dialog
        ref="modal"
        @close="term = ''"
        :aria-label="
            en
                ? 'Search OLT, site, name or ONU serial Ctrl K'
                : 'Cari OLT, lokasi, nama atau seri ONU Ctrl K'
        "
        @click.self="modal?.close()"
    >
        <form @submit.prevent="search">
            <Search /><input
                type="search"
                v-model="term"
                autofocus
                maxlength="64"
                :aria-label="en ? 'Search' : 'Cari'"
                :placeholder="
                    en
                        ? 'OLT, site, name or ONU serial'
                        : 'OLT, lokasi, nama atau seri ONU'
                "
            /><button
                type="button"
                @click="modal?.close()"
                :aria-label="en ? 'Close' : 'Tutup'"
            >
                <X />
            </button>
        </form>
        <Link
            v-for="o in results"
            :key="o.id"
            :href="root + '/olts/' + o.id + '/ports'"
            ><Server />{{ o.name }} · {{ o.site }}<ArrowRight
        /></Link>
        <div role="status" class="hint" v-if="term.trim()">
            {{
                loading
                    ? en
                        ? "Searching…"
                        : "Mencari…"
                    : failed
                      ? en
                          ? "ONU preview unavailable"
                          : "Pratinjau ONU tidak tersedia"
                      : onus.length
                        ? "ONU"
                        : en
                          ? "No matching ONU"
                          : "Tidak ada ONU yang cocok"
            }}
        </div>
        <Link
            v-for="onu in onus"
            :key="onu.id"
            class="quick-onu"
            :href="
                root +
                '/onus/' +
                onu.id +
                '?q=' +
                encodeURIComponent(term.trim())
            "
            ><Router /><span
                >{{ onu.identity.name || onu.identity.serial
                }}<small>{{ onu.identity.serial }} · {{ onu.olt }}</small></span
            ><ArrowRight
        /></Link>
        <Link :href="root + '/onus?q=' + encodeURIComponent(term.trim())"
            ><Router />{{
                term.trim()
                    ? (en ? "Search ONU" : "Cari ONU") +
                      " “" +
                      term.trim() +
                      "”"
                    : en
                      ? "All ONUs"
                      : "Semua ONU"
            }}<ArrowRight
        /></Link>
    </dialog>
</template>
<style scoped>
.quick {
    flex: 1;
    max-width: 510px;
    justify-content: start;
    color: var(--muted);
    background: var(--bg);
    border-color: var(--border);
    font-weight: 400;
}
kbd {
    font-size: 12px;
    border: 1px solid var(--border);
    border-radius: 5px;
    padding: 0 6px;
    margin-left: auto;
}
dialog {
    margin: 10vh auto auto;
    max-height: 80dvh;
    overflow-y: auto;
    border-radius: 16px;
    width: min(540px, 94vw);
    border: 1px solid var(--border);
    color: var(--text);
    background: var(--paper);
    padding: 10px;
}
dialog::backdrop {
    background: #020b1cb5;
    backdrop-filter: blur(5px);
}
form,
a {
    display: flex;
    align-items: center;
    padding: 10px;
    gap: 10px;
    overflow-wrap: anywhere;
}
form {
    border-bottom: 1px solid var(--border);
}
input {
    flex: 1;
    min-width: 0;
}
a:hover {
    background: var(--alt);
}
a svg:last-child {
    margin-left: auto;
}
@media (max-width: 930px) {
    kbd {
        display: none;
    }
}
@media (max-width: 760px) {
    .quick {
        flex: none;
        justify-content: center;
        background: none;
        border: none;
        padding: 4px;
    }
    .quick span {
        position: absolute;
        width: 1px;
        height: 1px;
        overflow: hidden;
        clip-path: inset(50%);
    }
}
.hint,
small {
    color: var(--muted);
    font-weight: 400;
}
.hint {
    padding: 10px 10px 0;
    font-size: 12px;
}
dialog form {
    position: sticky;
    top: -10px;
    background: var(--paper);
}
</style>
