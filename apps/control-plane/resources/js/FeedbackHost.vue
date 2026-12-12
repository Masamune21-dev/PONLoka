<script setup lang="ts">
import { ref, watch, onUnmounted } from "vue";
import { router } from "@inertiajs/vue3";
import { CircleCheck, CircleAlert, Info, X, TriangleAlert } from "@lucide/vue";
import { notify, prompt, answer, dismiss, notices } from "./feedback";
const dialog = ref<HTMLDialogElement>();
watch(
    prompt,
    (value) => {
        if (value) dialog.value?.showModal();
        else dialog.value?.close();
    },
    { flush: "post" },
);
const off = router.on("before", ({ detail }) => {
    if (!detail.visit.only.length && prompt.value) answer(false);
});
const invalid = router.on("invalid", (event) => {
    const status = event.detail.response.status;
    if (status < 400) return;
    event.preventDefault();
    const en = document.documentElement.lang === "en";
    const message =
        status === 419 || status === 401
            ? en
                ? "Session expired. Reload and sign in again."
                : "Sesi berakhir. Muat ulang lalu masuk kembali."
            : status === 403 || status === 404
              ? en
                  ? "Access denied or record unavailable."
                  : "Akses ditolak atau data tidak tersedia."
              : status === 429
                ? en
                    ? "Too many requests. Try again shortly."
                    : "Terlalu banyak permintaan. Coba lagi sebentar."
                : en
                  ? "Request failed. Refresh to check the latest status."
                  : "Permintaan gagal. Muat ulang untuk memeriksa status terbaru.";
    notify(message, "error");
});
onUnmounted(() => {
    invalid();
    off();
    answer(false);
});
</script>
<template>
    <div class="toast-stack">
        <div
            v-for="n in notices"
            :key="n.id"
            class="toast"
            :class="n.kind"
            :role="n.kind === 'error' ? 'alert' : 'status'"
        >
            <component
                :is="
                    n.kind === 'success'
                        ? CircleCheck
                        : n.kind === 'error'
                          ? CircleAlert
                          : Info
                "
                aria-hidden="true"
            /><span>{{ n.message }}</span>
            <button
                type="button"
                :aria-label="
                    n.en ? 'Dismiss notification' : 'Tutup pemberitahuan'
                "
                @click="dismiss(n.id)"
            >
                <X />
            </button>
        </div>
    </div>
    <dialog
        ref="dialog"
        class="nms-dialog confirm-dialog"
        aria-labelledby="confirm-title"
        aria-describedby="confirm-description"
        @cancel.prevent="answer(false)"
    >
        <template v-if="prompt">
            <h2 id="confirm-title">
                <TriangleAlert class="warn" />{{ prompt.title }}
            </h2>
            <p id="confirm-description">{{ prompt.message }}</p>
            <div class="confirm-buttons">
                <button type="button" autofocus @click="answer(false)">
                    {{ prompt.en ? "Cancel" : "Batal" }}
                </button>
                <button type="button" class="primary" @click="answer(true)">
                    {{ prompt.accept }}
                </button>
            </div>
        </template>
    </dialog>
</template>
<style scoped>
.toast-stack {
    position: fixed;
    z-index: 90;
    top: 16px;
    right: 16px;
    width: min(374px, calc(100vw - 32px));
    display: grid;
    gap: 10px;
    pointer-events: none;
}
.toast {
    pointer-events: auto;
    display: flex;
    gap: 10px;
    align-items: center;
    padding: 10px 10px 10px 14px;
    border-radius: 12px;
    background: var(--paper);
    box-shadow: 0 6px 30px #02081726;
    border: 1px solid var(--line);
    border-left: 4px solid var(--tone);
    font-size: 14px;
    --tone: var(--accent);
}
.success {
    --tone: var(--green);
}
.error {
    --tone: var(--red);
}
.toast > svg {
    color: var(--tone);
    flex: none;
}
.toast span {
    flex: 1;
    overflow-wrap: anywhere;
}
.toast button {
    border: none;
    padding: 6px;
}
.confirm-buttons {
    display: flex;
    justify-content: flex-end;
    flex-wrap: wrap;
    gap: 10px;
}
#confirm-description {
    white-space: pre-line;
    overflow-wrap: anywhere;
    color: var(--muted);
    margin: 14px 0 22px;
    line-height: 1.6;
}
</style>
