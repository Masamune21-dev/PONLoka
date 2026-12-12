<script setup lang="ts">
import { ref, onBeforeUnmount, nextTick } from "vue";
import { SquareTerminal, X } from "@lucide/vue";
import axios from "axios";
import { confirmAction, notify } from "./feedback";
const p = defineProps<{ url: string; name: string; en: boolean }>();
const t = (a: string, b: string) => (p.en ? b : a);
const modal = ref<HTMLDialogElement>(),
    screen = ref<HTMLDivElement>(),
    status = ref(""),
    busy = ref(false);
let dispose = () => {};
async function connect() {
    if (busy.value) return;
    busy.value = true;
    try {
        if (
            !(await confirmAction(
                "Terminal CLI · " + p.name,
                t(
                    "Perintah langsung dijalankan di OLT dengan hak akun Telnet. Koneksi dari server ke OLT tidak terenkripsi. Sesi berakhir setelah 3 menit tanpa input atau maksimal 15 menit.",
                    "Commands run directly with the Telnet account’s privileges. The server to OLT connection is unencrypted. Sessions expire after 3 idle minutes or 15 minutes total.",
                ),
                t("Hubungkan", "Connect"),
                p.en,
            )) ||
            !modal.value
        )
            return;
        const [{ Terminal }, { FitAddon }] = await Promise.all([
            import("@xterm/xterm"),
            import("@xterm/addon-fit"),
            import("@xterm/xterm/css/xterm.css"),
        ]);
        if (!modal.value) return;
        const { data } = await axios.post(p.url + "/terminal", {
            confirm: true,
        });
        if (!modal.value || !data.ticket) throw Error();
        modal.value.showModal();
        status.value = t("Menghubungkan…", "Connecting…");
        await nextTick();
        const term = new Terminal({
            cursorBlink: true,
            fontSize: 14,
            scrollback: 2500,
            theme: {
                background: "#081625",
                foreground: "#e1edf8",
                cursor: "#55dece",
            },
            fontFamily: '"IBM Plex Mono",monospace',
        });
        const fit = new FitAddon();
        term.loadAddon(fit);
        term.open(screen.value!);
        fit.fit();
        const observer = new ResizeObserver(() => fit.fit());
        observer.observe(screen.value!);
        const url = new URL("/ws/olt", location.href);
        url.protocol = location.protocol === "https:" ? "wss:" : "ws:";
        if (
            !data.same_origin &&
            url.protocol === "ws:" &&
            ["127.0.0.1", "localhost"].includes(location.hostname)
        )
            url.port = import.meta.env.VITE_OLT_WS_PORT || "8182";
        const socket = new WebSocket(url);
        socket.binaryType = "arraybuffer";
        let ready = false;
        dispose = () => {
            socket.onclose = null;
            socket.onmessage = null;
            socket.close();
            observer.disconnect();
            term.dispose();
            dispose = () => {};
        };
        socket.onopen = () => socket.send(data.ticket);
        socket.onmessage = ({ data }) => {
            if (data === "ready") {
                ready = true;
                status.value = t("Terhubung", "Connected");
                term.focus();
            } else if (ready && data instanceof ArrayBuffer)
                term.write(new Uint8Array(data));
        };
        term.onData((input) => {
            if (ready && socket.readyState === WebSocket.OPEN)
                socket.send(input.replace(/\r\n?|\n/g, "\r\n"));
        });
        socket.onclose = ({ code }) => {
            status.value = ready
                ? t("Sesi berakhir", "Session ended")
                : code === 4003
                  ? t("Login Telnet gagal", "Telnet login failed")
                  : code === 1006
                    ? t(
                          "Koneksi WebSocket gagal. Periksa jalur /ws/olt dan alamat aplikasi.",
                          "WebSocket failed. Check /ws/olt and the application origin.",
                      )
                    : t(
                          "Periksa izin, sesi, atau operasi OLT yang aktif.",
                          "Check permissions, session or active OLT operations.",
                      );
            ready = false;
            term.options.disableStdin = true;
        };
    } catch {
        modal.value?.close();
        dispose();
        notify(
            t(
                "Terminal tidak dapat dibuka. Periksa izin dan profil Telnet.",
                "Cannot open terminal. Check access and Telnet profile.",
            ),
            "error",
        );
    } finally {
        busy.value = false;
    }
}
onBeforeUnmount(() => dispose());
</script>
<template>
    <button type="button" :disabled="busy" @click="connect">
        <SquareTerminal />CLI
    </button>
    <Teleport to="body"
        ><dialog
            class="terminal"
            ref="modal"
            @close="dispose()"
            aria-label="Terminal CLI"
        >
            <div class="bar">
                <strong>{{ name }} · CLI</strong
                ><span role="status">{{ status }}</span>
                <button type="button" @click="modal?.close()">
                    <X />{{ t("Tutup", "Close") }}
                </button>
            </div>
            <div ref="screen" class="screen"></div></dialog
    ></Teleport>
</template>
<style scoped>
.terminal {
    margin: auto;
    width: min(1080px, 96vw);
    max-width: 96vw;
    background: #081625;
    color: #edf7ff;
    padding: 0;
    border: 1px solid #354c63;
    border-radius: 14px;
    overflow: hidden;
}
.terminal::backdrop {
    background: #020c1bb5;
}
.bar {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 10px 16px;
    background: #10243b;
    flex-wrap: wrap;
}
.bar span {
    color: #aac9da;
    font-size: 13px;
}
.bar button {
    margin-left: auto;
    color: #fff;
    background: #203d56;
    border-color: #7999b4;
}
.bar button:hover {
    background: #315572;
    border-color: #b8d8ed;
}
.bar button:focus-visible {
    outline: 2px solid #5eead4;
    outline-offset: 3px;
}
.screen {
    height: min(65dvh, 640px);
    padding: 14px;
}
</style>
