<script setup lang="ts">
import "@fontsource-variable/manrope";
import Brand from "./Brand.vue";
import OpticalScene from "./OpticalScene.vue";
import { ArrowRight, RadioTower, Activity, FileChartColumn } from "@lucide/vue";
const en = document.documentElement.lang === "en";
const t = (id: string, eng: string) => (en ? eng : id);
const features = [
    [
        RadioTower,
        t("Port PON", "PON ports"),
        t(
            "Lihat status port dan daftar ONU yang terhubung.",
            "Check port status and connected ONUs.",
        ),
        t("Cek ONU yang terhubung.", "View connected ONUs."),
    ],
    [
        Activity,
        t("Riwayat sinyal", "Signal history"),
        t(
            "Cocokkan perubahan daya RX dengan waktu alarm LOS.",
            "Compare RX levels with the timing of LOS alarms.",
        ),
        t("Bandingkan RX dan alarm LOS.", "Compare RX and LOS alarms."),
    ],
    [
        FileChartColumn,
        t("Laporan jaringan", "Network reports"),
        t(
            "Unduh laporan per OLT atau port dalam PDF, Excel, atau CSV.",
            "Export reports by OLT or port to PDF, Excel or CSV.",
        ),
        t("Unduh PDF, Excel, atau CSV.", "Download PDF, Excel or CSV."),
    ],
] as const;
</script>
<template>
    <div class="landing">
        <div class="mast" role="banner">
            <Brand />
            <a href="/login">{{ t("Masuk", "Sign in") }}<ArrowRight /></a>
        </div>
        <main>
            <div class="hero">
                <div class="copy">
                    <div class="eyebrow">ZTE C300 <span>/</span> C320</div>
                    <h1 v-if="en">Your network,<br /><em>in focus.</em></h1>
                    <h1 v-else>Jaringan optik<br />dalam <em>kendali.</em></h1>
                    <p>
                        {{
                            t(
                                "Pantau OLT, periksa sinyal ONU, dan telusuri gangguan pelanggan dari satu dasbor.",
                                "Monitor OLTs, check ONU signals and trace customer issues from one dashboard.",
                            )
                        }}
                    </p>
                    <a href="/login"
                        >{{ t("Buka dasbor", "Open dashboard") }}<ArrowRight
                    /></a>
                </div>
                <div class="illustration"><OpticalScene class="scene" /></div>
            </div>
            <div id="features">
                <section
                    v-for="[icon, title, body, brief] in features"
                    :key="title"
                >
                    <component :is="icon" />
                    <h2>{{ title }}</h2>
                    <p>
                        <span class="full">{{ body }}</span
                        ><span class="brief">{{ brief }}</span>
                    </p>
                </section>
            </div>
        </main>
    </div>
</template>
<style scoped>
.landing {
    --accent: #6de9d5;
    background:
        radial-gradient(ellipse at 76% 36%, #113350, transparent 48%), #061324;
    color: #f3f8ff;
    font-family: "Manrope Variable", "IBM Plex Sans", sans-serif;
    font-weight: 450;
    min-height: 100vh;
    min-height: 100dvh;
    display: flex;
    flex-direction: column;
    padding-inline: max(6vw, calc((100% - 1440px) / 2));
    overflow-x: clip;
}
.mast,
.mast a,
.copy a {
    display: flex;
    align-items: center;
}
.mast {
    min-height: clamp(64px, 9.4dvh, 94px);
    border-bottom: 1px solid #adc9ef29;
    justify-content: space-between;
}
.mast .brand {
    font-size: 24px;
    font-weight: 760;
    letter-spacing: -0.045em;
    gap: 9px;
}
a {
    font-weight: 690;
    gap: 14px;
    border-radius: 8px;
    transition: background 0.18s;
}
a:hover {
    text-decoration: none;
}
.mast a {
    border: 1px solid #bce6ff50;
    padding: 9px 17px;
    color: #e2eefc;
}
.mast a:hover {
    background: #ffffff12;
}
main {
    display: flex;
    flex-direction: column;
    flex: 1;
}
.hero {
    flex: 1;
    display: grid;
    grid-template-columns: 48% 52%;
    align-items: center;
}
.copy {
    position: relative;
    z-index: 1;
    padding-block: clamp(20px, 4dvh, 64px);
}
.eyebrow {
    font:
        500 clamp(12px, 1vw, 14px) "IBM Plex Mono",
        monospace;
    letter-spacing: 0.1em;
    color: var(--accent);
    display: flex;
    align-items: center;
    gap: 12px;
}
.eyebrow::before {
    content: "";
    width: 28px;
    height: 2px;
    background: currentColor;
}
.eyebrow span {
    color: #7ba5b9;
}
h1 {
    font-size: clamp(38px, min(5.32vw, 9.1dvh), 86px);
    letter-spacing: -0.04em;
    word-spacing: 0.025em;
    line-height: 1.1;
    font-weight: 730;
    margin: clamp(14px, 2.25dvh, 26px) 0;
}
em {
    font-style: normal;
    color: var(--accent);
}
.copy p {
    font-size: clamp(16px, min(1.34vw, 2.28dvh), 20px);
    line-height: 1.6;
    color: #bbcee1;
    max-width: 43ch;
    text-wrap: pretty;
}
.copy a {
    width: fit-content;
    gap: 24px;
    padding: clamp(11px, 1.6dvh, 15px) 22px;
    margin-top: clamp(20px, 3.5dvh, 36px);
    color: #062136;
    background: var(--accent);
    font-size: 16px;
}
.copy a:hover {
    background: #abfff0;
}
.illustration {
    position: relative;
    align-self: stretch;
    min-width: 0;
    min-height: 0;
    container-type: size;
}
.scene {
    position: absolute;
    width: min(123%, 133cqh);
    height: auto;
    top: 50%;
    left: 53%;
    transform: translate(-50%, -50%);
}
#features {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    border-top: 1px solid #adc9ef38;
    gap: clamp(24px, 4vw, 76px);
    padding-block: clamp(22px, 4dvh, 52px);
}
section {
    display: grid;
    grid-template-columns: auto 1fr;
    column-gap: 14px;
    align-content: start;
}
section svg {
    width: 22px;
    height: 22px;
    color: var(--accent);
    margin-top: 2px;
}
h2 {
    font-size: clamp(17px, 1.36vw, 21px);
    font-weight: 710;
    letter-spacing: -0.025em;
    line-height: 1.35;
}
section p {
    grid-column: 2;
    color: #aec4da;
    line-height: 1.55;
    font-size: clamp(14px, 1.1vw, 16px);
    margin-top: 7px;
}
@media (max-width: 1000px) {
    .landing {
        padding-inline: 4vw;
    }
    section {
        column-gap: 9px;
    }
    section p {
        grid-column: 1/-1;
    }
}
@media (max-width: 900px) and (orientation: portrait), (max-width: 560px) {
    .landing {
        padding-inline: 6vw;
    }
    .mast {
        min-height: clamp(56px, 8dvh, 74px);
    }
    .mast .brand {
        font-size: 21px;
    }
    .mast a {
        padding: 7px 13px;
        font-size: 13px;
    }
    .hero {
        grid-template-columns: 1fr;
        grid-template-rows: auto 1fr;
    }
    .copy {
        padding: clamp(15px, 3dvh, 32px) 0 0;
    }
    h1 {
        font-size: clamp(33px, min(10.9vw, 6dvh), 62px);
        margin: 12px 0;
    }
    .copy p {
        font-size: clamp(14px, 1.95dvh, 17px);
        line-height: 1.45;
    }
    .copy a {
        font-size: 14px;
        padding: 11px 17px;
        margin-top: 16px;
    }
    .illustration {
        min-height: 140px;
    }
    .scene {
        left: 50%;
        width: min(114%, max(160px, 148cqh));
    }
    #features {
        grid-template-columns: 1fr;
        gap: clamp(10px, 1.7dvh, 18px);
        padding-block: clamp(14px, 2.4dvh, 28px);
    }
    section {
        column-gap: 12px;
    }
    section svg {
        width: 18px;
        height: 18px;
    }
    h2 {
        font-size: 15px;
    }
    section p {
        grid-column: 2;
        font-size: 13px;
        line-height: 1.4;
        margin-top: 2px;
    }
}
@media (max-height: 700px) {
    .copy {
        padding-top: 16px;
    }
    #features {
        padding-block: 12px;
    }
    .eyebrow {
        font-size: 11px;
    }
    h1 {
        margin-block: 10px;
    }
    .copy a {
        margin-top: 14px;
    }
}
@media (max-height: 600px) and (max-width: 560px) {
    .illustration {
        min-height: 110px;
    }
    .copy p {
        font-size: 13px;
    }
    .copy a {
        padding: 9px 15px;
    }
    #features {
        gap: 8px;
    }
    section p {
        font-size: 12px;
    }
}
@media (max-height: 500px) and (min-width: 561px) {
    .mast {
        min-height: 52px;
    }
    .copy {
        padding-block: 12px;
    }
    h1 {
        font-size: min(5vw, 8.4dvh);
    }
    .copy p,
    section p {
        font-size: 13px;
        line-height: 1.4;
    }
    .copy a {
        padding: 8px 14px;
        font-size: 14px;
    }
    h2 {
        font-size: 15px;
    }
    section p {
        grid-column: 1/-1;
    }
}
.brief {
    display: none;
}
@media (max-width: 560px) and (max-height: 745px), (max-height: 500px) {
    .full {
        display: none;
    }
    .brief {
        display: inline;
    }
}
@media (min-width: 561px) and (max-width: 900px) and (orientation: portrait) {
    .copy {
        padding-top: 4dvh;
    }
    #features {
        grid-template-columns: repeat(3, minmax(0, 1fr));
        gap: 24px;
        padding-block: 3dvh;
    }
    section p {
        grid-column: 1/-1;
        font-size: 14px;
    }
    h2 {
        font-size: 16px;
    }
}
</style>
