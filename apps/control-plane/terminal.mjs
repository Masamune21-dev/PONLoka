import { spawn } from "node:child_process";
import { createServer } from "node:http";
import { WebSocketServer, WebSocket } from "ws";
import { fileURLToPath } from "node:url";

import { parseEnv } from "node:util";
import { readFileSync } from "node:fs";
const config = parseEnv(readFileSync(new URL(".env", import.meta.url), "utf8"));
const origins = new Set(
    (process.env.OLT_WS_ORIGINS || config.OLT_WS_ORIGINS || config.APP_URL)
        .split(",")
        .map((value) => new URL(value.trim()).origin),
);
for (const origin of [...origins]) {
    const local = new URL(origin);
    if (["127.0.0.1", "localhost"].includes(local.hostname)) {
        local.hostname =
            local.hostname === "localhost" ? "127.0.0.1" : "localhost";
        origins.add(local.origin);
    }
}
const server = createServer((_, res) => res.writeHead(404).end());
const gateway = new WebSocketServer({
    noServer: true,
    maxPayload: 16384,
    perMessageDeflate: false,
});
server.on("upgrade", (req, socket, head) => {
    const origin = req.headers.origin;
    if (
        req.url != "/ws/olt" ||
        !origins.has(origin) ||
        origin.length > 512 ||
        !/^https?:\/\/[^/]+$/.test(origin) ||
        gateway.clients.size >= 16
    ) {
        socket.destroy();
        return;
    }
    gateway.handleUpgrade(req, socket, head, (ws) =>
        gateway.emit("connection", ws, origin),
    );
});
gateway.on("connection", (ws, origin) => {
    let child,
        ready = false,
        header = Buffer.alloc(0);
    const timeout = setTimeout(() => ws.close(4001), 15000);
    const pulse = setInterval(() => {
        if (ws.isAlive === false) return ws.terminate();
        ws.isAlive = false;
        ws.ping();
    }, 20000);
    ws.on("pong", () => (ws.isAlive = true));
    ws.on("error", () => ws.terminate());
    ws.on("close", () => {
        clearTimeout(timeout);
        clearInterval(pulse);
        if (child) {
            child.stdin.end();
            const kill = setTimeout(() => child.kill(), 12000);
            child.once("exit", () => clearTimeout(kill));
            kill.unref();
        }
    });
    ws.on("message", (data, binary) => {
        if (child) {
            if (!ready || binary || child.stdin.writableLength > 65536)
                return ws.close(4002);
            child.stdin.write(data);
            return;
        }
        if (binary || !/^[a-f0-9]{64}$/.test(data.toString()))
            return ws.close(4001);
        child = spawn(
            "php",
            ["artisan", "nms:terminal-bridge", "--no-interaction"],
            {
                cwd: fileURLToPath(new URL(".", import.meta.url)),
                stdio: ["pipe", "pipe", "ignore"],
            },
        );
        child.on("error", () => ws.close(4001));
        child.stdin.on("error", () => ws.close(4001));
        child.on("close", (code) =>
            ws.close(code === 2 ? 4003 : ready ? 1000 : 4001),
        );
        child.stdout.on("data", (chunk) => {
            if (ws.readyState !== WebSocket.OPEN) return;
            if (!ready) {
                header = Buffer.concat([header, chunk]);
                if (header.length < 6) return;
                if (header.subarray(0, 6).toString() !== "READY\n")
                    return ws.close(4001);
                ready = true;
                clearTimeout(timeout);
                chunk = header.subarray(6);
                header = null;
                ws.send("ready");
            }
            if (ws.bufferedAmount > 1048576) return ws.close(4002);
            if (chunk.length) ws.send(chunk);
        });
        child.stdin.write(
            JSON.stringify({ ticket: data.toString(), origin }) + "\n",
        );
    });
});
server.listen(Number(process.env.OLT_WS_PORT || 8182), "127.0.0.1");
