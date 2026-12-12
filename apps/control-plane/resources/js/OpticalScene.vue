<script setup lang="ts">
import { onMounted, onUnmounted, ref } from "vue";
const canvas = ref<HTMLCanvasElement>();
type Point = [number, number];
let stop = () => {};
onUnmounted(() => stop());
onMounted(() => {
    const el = canvas.value!,
        ctx = el.getContext("2d");
    if (!ctx) return;
    const reduced = matchMedia("(prefers-reduced-motion: reduce)");
    let frame = 0,
        mx = 0,
        my = 0,
        dx = 0,
        dy = 0,
        last = 0;
    function pointer(e: PointerEvent) {
        mx = e.clientX / innerWidth - 0.5;
        my = e.clientY / innerHeight - 0.5;
    }
    const paint = (stamp: number) => {
        const rect = el.getBoundingClientRect();
        if (!reduced.matches) frame = requestAnimationFrame(paint);
        if (rect.bottom < 0 || (!reduced.matches && stamp - last < 32)) return;
        last = stamp;
        const t = reduced.matches ? 0 : stamp * 0.001;
        dx += (mx - dx) * 0.064;
        dy += (my - dy) * 0.064;
        const w = rect.width,
            h = rect.height,
            dpr = Math.min(devicePixelRatio, 2);
        if (
            el.width !== Math.round(w * dpr) ||
            el.height !== Math.round(h * dpr)
        ) {
            el.width = Math.round(w * dpr);
            el.height = Math.round(h * dpr);
        }
        ctx.setTransform((w * dpr) / 820, 0, 0, (h * dpr) / 680, 0, 0);
        ctx.clearRect(0, 0, 820, 680);
        const yaw = 0.49 + (t ? dx * 0.35 + 0.04 * Math.sin(t * 0.64) : 0),
            pitch = 0.36 + (t ? dy * 0.25 : 0);
        const cy = Math.cos(yaw),
            sy = Math.sin(yaw),
            cp = Math.cos(pitch),
            sp = Math.sin(pitch);
        const project = (x: number, y: number, z: number): Point => {
            const depth = x * sy + z * cy,
                scale = 1600 / (1600 + depth * cp - y * sp);
            return [
                374 + (x * cy - z * sy) * scale,
                309 +
                    (y * cp - depth * sp) * scale +
                    9 * Math.sin(t * 0.93) +
                    (t ? Math.min(scrollY, 650) * 0.15 : 0),
            ];
        };
        const path = (
            points: Point[],
            stroke: string,
            width = 1,
            fill?: string,
        ) => {
            ctx.beginPath();
            ctx.moveTo(...points[0]);
            for (let i = 1; i < points.length; i++) ctx.lineTo(...points[i]);
            if (fill) {
                ctx.closePath();
                ctx.fillStyle = fill;
                ctx.fill();
            }
            ctx.lineWidth = width;
            ctx.strokeStyle = stroke;
            ctx.stroke();
        };
        const front = (
            x: number,
            y: number,
            width: number,
            height: number,
            color: string,
            edge: string,
            z = -97,
        ) => {
            path(
                [
                    project(x, y, z),
                    project(x + width, y, z),
                    project(x + width, y + height, z),
                    project(x, y + height, z),
                ],
                edge,
                0.9,
                color,
            );
        };
        for (let i = -600; i <= 600; i += 64) {
            path([project(-620, 186, i), project(620, 186, i)], "#80ccff18");
            path([project(i, 186, -620), project(i, 186, 620)], "#80ccff18");
        }
        const shadow = ctx.createRadialGradient(362, 464, 5, 362, 464, 300);
        shadow.addColorStop(0, "#00e5bf33");
        shadow.addColorStop(1, "#00adc000");
        ctx.fillStyle = shadow;
        ctx.fillRect(0, 120, 820, 560);
        // Extruded chassis, recessed face plates and optical transceivers.
        const box = (
            x: number,
            y: number,
            z: number,
            a: number,
            b: number,
            d: number,
            top: string,
            side: string,
            face: string,
            edge: string,
        ) => {
            path(
                [
                    project(x, y, z + d),
                    project(x + a, y, z + d),
                    project(x + a, y, z),
                    project(x, y, z),
                ],
                edge,
                1,
                top,
            );
            path(
                [
                    project(x, y, z + d),
                    project(x, y, z),
                    project(x, y + b, z),
                    project(x, y + b, z + d),
                ],
                edge,
                1,
                side,
            );
            front(x, y, a, b, face, edge, z);
        };
        box(
            -238,
            -106,
            -96,
            476,
            212,
            192,
            "#23435d",
            "#122b43",
            "#0b2035",
            "#7094aa",
        );
        for (let i = 0; i < 24; i++) {
            const x = -189 + i * 16;
            path([project(x, -106, 39), project(x, -106, 75)], "#10283e", 6);
            path(
                [project(x + 4, -106, 39), project(x + 4, -106, 75)],
                "#44667e",
                1,
            );
        }
        for (let i = 0; i < 15; i++)
            path(
                [
                    project(-238, -77 + i * 11, -66),
                    project(-238, -77 + i * 11, 62),
                ],
                "#071b31",
                4,
            );
        for (let i = 0; i < 2; i++) {
            front(-232, i ? 83 : -101, 464, 18, "#294864", "#54758e");
            for (let j = 0; j < 57; j++)
                front(
                    -222 + j * 7.85,
                    i ? 88 : -96,
                    3,
                    8,
                    "#081c30",
                    "#101f35",
                );
        }
        for (let i = 0; i < 14; i++) {
            const x = -223 + i * 32;
            front(x, -78, 28, 156, "#244058", "#68879b");
            front(x + 2, -76, 24, 152, "#132d43", "#35556c");
            front(x + 5, -70, 18, 8, "#63809a", "#90abc2");
            front(x + 7, 60, 14, 12, "#26455f", "#557790");
            for (let j = 0; j < 8; j++) {
                const y = -49 + j * 13;
                front(x + 5, y, 13, 9, "#02101f", "#56758c");
                const light =
                    i < 11 &&
                    j < 6 &&
                    Math.sin(i * 8 + j * 37 + t * 1.6) > 0.05;
                front(
                    x + 20,
                    y + 2,
                    3,
                    4,
                    light ? "#a5ffed" : "#3e647a",
                    light ? "#34ffd9" : "#3b5869",
                );
            }
        }
        const colors = ["#57f9cd", "#58ceff", "#6b98ff", "#97fff0"];
        for (let i = 13; i >= 0; i--) {
            const x = -218 + i * 32,
                y = -36 + (i % 4) * 13,
                color = colors[i % 4];
            box(
                x,
                y,
                -119,
                13,
                9,
                22,
                "#b7ccd9",
                "#436588",
                "#328788",
                "#a3eada",
            );
            const start = project(x + 6, y + 5, -120);
            const points: Point[] = [];
            for (let j = 0; j <= 90; j++) {
                const u = j / 90,
                    v = 1 - u;
                points.push([
                    start[0] + u * (960 - start[0]) * (0.32 + 0.68 * u),
                    start[1] +
                        u * v * (604 - i * 11) +
                        u * (86 + i * 11) +
                        u * u * (Math.sin(t * 0.75 + i * 0.24) * 28 - 180),
                ]);
            }
            path(points, "#021328", 5);
            path(points, color + "80", 3);
            path(points, color, 1);
            const pos = Math.floor((t * 24 + i * 17) % 89);
            ctx.shadowBlur = 12;
            ctx.shadowColor = color;
            path(points.slice(pos, pos + 3), "#efffff", 2.6);
            ctx.shadowBlur = 0;
        }
    };
    const restart = () => {
        cancelAnimationFrame(frame);
        last = -100;
        paint(performance.now());
    };
    const observer = new ResizeObserver(restart);
    observer.observe(el);
    window.addEventListener("pointermove", pointer);
    reduced.addEventListener("change", restart);
    stop = () => {
        cancelAnimationFrame(frame);
        observer.disconnect();
        window.removeEventListener("pointermove", pointer);
        reduced.removeEventListener("change", restart);
    };
});
</script>
<template><canvas ref="canvas" aria-hidden="true"></canvas></template>
<style scoped>
canvas {
    display: block;
    width: 100%;
    aspect-ratio: 820/680;
    mask-image:
        linear-gradient(to right, transparent, #000 14%, #000 98%, transparent),
        linear-gradient(transparent, #000 18%, #000 83%, transparent);
    mask-composite: intersect;
}
</style>
