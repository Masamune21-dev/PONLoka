import { chromium } from "playwright";
import { AxeBuilder } from "@axe-core/playwright";
import assert from "node:assert/strict";
const browser = await chromium.launch();
try {
    const ctx = await browser.newContext({
        viewport: { width: 1440, height: 900 },
    });
    const page = await ctx.newPage();
    page.setDefaultTimeout(6000);
    page.on("pageerror", (err) => console.error(err));
    page.on("response", (r) => {
        if (r.status() >= 400) console.error(r.url(), r.status());
    });
    await page.goto("http://127.0.0.1:8181/login");
    await check("login");
    await page.setViewportSize({ width: 320, height: 700 });
    await check("login-mobile");
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.fill("input[type=email]", "noc@example.test");
    await page.fill("input[type=password]", process.env.LAB_PASSWORD);
    await page.click("button.primary");
    await page.getByText("Ringkasan jaringan").waitFor();
    const summary = await page.evaluate(async () => {
        const tenant = location.pathname.split("/")[2];
        const response = await fetch("/api/v2/tenants/" + tenant + "/summary", {
            headers: { Accept: "application/json" },
        });
        return response.json();
    });
    assert.equal(summary.data.total, 16);
    async function check(label) {
        await page.mouse.move(0, 0);
        assert.match(await page.title(), /PONLoka/);
        await page.evaluate(() => document.fonts.ready);
        await page.locator("#nprogress").waitFor({ state: "detached" });
        await page.screenshot({ path: "/tmp/kv-" + label + ".png" });
        const { violations } = await new AxeBuilder({ page })
            .withTags(["wcag2a", "wcag2aa", "wcag21aa", "wcag22aa"])
            .analyze();
        assert.deepEqual(
            violations.map((v) => [v.id, v.nodes.map((n) => n.target)]),
            [],
        );
        assert(
            await page.evaluate(() => document.body.scrollWidth <= innerWidth),
        );
    }
    await check("overview");
    const profile = page.locator("aside .user-profile");
    assert.equal(await profile.locator("strong").innerText(), "NOC Lab");
    assert.equal(await profile.locator("small").innerText(), "Admin");
    assert.equal(await page.locator("aside progress").count(), 0);
    await page.click(".collapse-nav");
    assert.equal(await page.locator(".shell.folded").count(), 1);
    assert.equal(await profile.locator(".avatar").innerText(), "NL");
    assert.equal(await profile.locator(".account-text").isVisible(), false);
    await page.click(".collapse-nav");
    await page.keyboard.press("Control+k");
    await page.fill("dialog input", "ZTEG00000002");
    await page.locator("dialog .quick-onu").first().waitFor();
    assert.equal(await page.locator("dialog .quick-onu").count(), 1);
    await page.fill("dialog input", "Sleman");
    await page.locator("dialog a").first().click();
    await page.waitForURL(/\/ports$/);
    await page.locator(".pon").waitFor();
    assert.equal(await page.locator(".port-card").count(), 2);
    assert.match(await page.locator(".crumbs").innerText(), /SLEMAN/);
    await page.locator(".pon button[aria-pressed]").click();
    assert.equal(await page.locator(".port-card").count(), 1);
    await checkBulk(ctx, page.url());
    await page.locator(".port-card").first().click();
    await page.locator("tbody code").first().waitFor();
    assert.equal(await page.locator("tbody tr").count(), 4);
    const firstLabel = await page
        .locator("td.onu-caption a")
        .first()
        .innerText();
    const firstDescription = await page
        .locator("td.onu-caption small")
        .first()
        .innerText();
    const field = page.locator(".filter input");
    await field.fill("ZTEG00000001");
    await field.fill("ZTEG00000002");
    await page.waitForURL(/q=ZTEG00000002/);
    assert.equal(await page.locator("tbody code").innerText(), "ZTEG00000002");
    assert(await field.evaluate((el) => document.activeElement === el));
    await field.fill("");
    await page.waitForURL(/\/onus$/);
    assert.equal(await page.locator("tbody tr").count(), 4);
    await page.selectOption(".filter select[aria-label=Status]", "los");
    await page.waitForURL(/status=los/);
    assert.equal(await page.locator("tbody tr").count(), 1);
    await page.selectOption(".filter select[aria-label=Status]", "");
    await page.waitForURL(/\/onus$/);
    await check("onus");
    await page.locator("thead .pick input").check();
    assert.equal(await page.locator("tbody .pick input:checked").count(), 4);
    await page.locator("tbody .pick input").first().uncheck();
    assert(
        await page
            .locator("thead .pick input")
            .evaluate((el) => el.indeterminate),
    );
    await page.locator(".bulk button").last().click();
    for (const width of [320, 768, 1024, 1280]) {
        await page.setViewportSize({ width, height: 800 });
        assert(
            await page
                .locator(".onu-list")
                .evaluate((el) => el.scrollWidth <= el.clientWidth + 1),
        );
        if (width === 320) {
            await check("onus-filters");
            await page.locator(".onu-list .action-trigger").first().click();
            const menu = page.locator("dialog.onu-actions[open]");
            await menu.waitFor();
            assert.equal(await menu.locator(".inspect").count(), 0);
            await check("onu-actions");
            await menu.getByText("Ubah nama dan deskripsi").click();
            await menu.locator("input").waitFor();
            await menu
                .getByRole("button", { name: "Simpan", exact: true })
                .click();
            await page.locator(".toast.success").waitFor();
            await page.locator(".toast.success button").click();
            await page.setViewportSize({ width, height: 900 });
            await page
                .locator(".onu-list")
                .evaluate((el) => el.scrollIntoView());
            await check("onus-mobile");
        }
    }
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.locator("tbody code").first().click();
    await page.locator(".optics").waitFor();
    await page.locator(".onu-label button").click();
    assert.equal(
        await page.locator(".onu-label input").inputValue(),
        firstLabel === "—" ? "" : firstLabel,
    );
    assert.equal(
        await page.locator(".onu-label textarea").inputValue(),
        firstDescription === "—" ? "" : firstDescription,
    );
    await page.locator(".onu-label button[type=button]").click();
    await page.locator(".back").click();
    await page.locator("tbody code").first().waitFor();
    const firstSerial = await page.locator("tbody code").first().innerText();
    await page.selectOption(".device-bar select", { index: 1 });
    await page.getByRole("heading", { name: "ONU · PON 1/2" }).waitFor();
    assert.notEqual(
        await page.locator("tbody code").first().innerText(),
        firstSerial,
    );
    await page.locator(".port-back").click();
    await page.locator(".pon").waitFor();
    await page.locator("nav a").first().click();
    await page.getByText("Ringkasan jaringan").waitFor();
    for (const width of [320, 375, 390, 768, 1024, 1280, 1920, 2560]) {
        await page.setViewportSize({ width, height: 800 });
        assert(
            await page.evaluate(() => document.body.scrollWidth <= innerWidth),
        );
        const gaps = await page
            .locator("main > .kpis, main > .dashboard")
            .evaluateAll((nodes) =>
                nodes.map((node) => getComputedStyle(node).gap),
            );
        assert.deepEqual(gaps, Array(2).fill(width <= 760 ? "12px" : "16px"));
        if (width === 390) await check("overview-mobile");
    }
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.locator("a[href$='status=online']").first().click();
    await page.locator("td.online").first().waitFor();
    assert.equal(await page.locator("tbody tr").count(), 11);
    await page.selectOption(".per-page select", "10");
    await page.waitForURL(/limit=10/);
    await page.locator("tbody .pick input").first().check();
    await page.locator(".pager [aria-label=Berikutnya]").click();
    await page.waitForURL(/page=2/);
    assert.equal(await page.locator("tbody tr").count(), 1);
    await page.locator("tbody .pick input").check();
    assert.equal(await page.locator(".bulk strong").innerText(), "2 dipilih");
    await page.locator(".pager [aria-label=Sebelumnya]").click();
    await page.waitForURL(/page=1/);
    assert.equal(await page.locator("tbody .pick input:checked").count(), 1);
    await page.locator(".bulk button").last().click();
    await page.selectOption(".per-page select", "50");
    await page.waitForURL(/limit=50/);
    await page.locator("tbody code").first().click();
    await page.locator(".optics").waitFor();
    const range = page.getByLabel("Rentang waktu");
    await range.selectOption("15m");
    await page.waitForURL(/window=15m/);
    await page.locator(".optics").scrollIntoViewIfNeeded();
    await check("history");
    if (await page.locator(".optics summary").count()) {
        await page.locator(".optics summary").click();
        await page.locator(".optics tbody tr").first().waitFor();
        if (await page.locator(".optics .plot").count()) {
            const readings = page.locator(".optics .stats .rx-badge");
            assert.equal(await readings.count(), 3);
            for (const badge of await readings.all())
                assert.match(await badge.innerText(), /-?\d+\.\d+/);
            assert.ok(
                await page
                    .locator(".optics tbody .rx-badge:not([data-level=none])")
                    .count(),
            );
        }
    }
    await page.setViewportSize({ width: 320, height: 740 });
    await page.locator(".optics").scrollIntoViewIfNeeded();
    await check("history-mobile");
    await range.selectOption("7d");
    await page.waitForURL(/window=7d/);
    await page.getByText(/Rata-rata per jam/).waitFor();
    await range.selectOption("365d");
    await page.waitForURL(/window=365d/);
    await page.getByText(/Rata-rata harian/).waitFor();
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.locator("nav a").first().click();
    await page.getByText("Ringkasan jaringan").waitFor();
    await page.getByRole("link", { name: "Polling", exact: true }).click();
    await page.getByRole("heading", { name: "Riwayat polling" }).waitFor();
    await check("polling");
    await page.locator(".job-states button").last().click();
    assert.equal(await page.locator(".poll-row .online").count(), 0);
    await page.locator(".job-states button").first().click();
    if (await page.locator("details").count()) {
        await page.locator("summary").first().click();
        await page.getByText("ID pekerjaan").first().waitFor();
        await page.setViewportSize({ width: 320, height: 740 });
        await check("polling-mobile");
        await page.setViewportSize({ width: 1440, height: 900 });
    }
    await page.locator("nav a").first().click();
    await page.getByRole("link", { name: /^OLT / }).first().click();
    await page.getByText("Inventaris OLT").waitFor();
    assert.equal(await page.locator(".pon").count(), 0);
    await check("olts");
    await page.setViewportSize({ width: 320, height: 740 });
    await check("olts-mobile");
    await page.setViewportSize({ width: 1440, height: 900 });
    const device = page.locator(".inventory .device").first();
    const ports = page
        .locator(".inventory .olt-actions a:visible")
        .filter({ hasText: "Port PON" })
        .first();
    assert.equal(
        await ports.getAttribute("href"),
        (await device.getAttribute("href")) + "/ports",
    );
    await device.click();
    await page.getByRole("heading", { name: "Detail OLT" }).waitFor();
    await page.goBack();
    await ports.click();
    await page.locator(".pon").waitFor();
    await page.locator(".device-link").click();
    await page.getByRole("heading", { name: "Detail OLT" }).waitFor();
    if (await page.locator(".agents").count()) {
        const lab = page.locator(".agents article").first();
        await lab.locator("summary").click();
        if (process.env.TEST_LAB_CONTROLS === "1") {
            await lab.getByRole("button", { name: "Jeda" }).click();
            await page.locator(".confirm-dialog[open] button.primary").click();
            await lab.getByText("Jadwal dijeda").waitFor();
            await lab.getByRole("button", { name: "Lanjutkan" }).click();
            await lab.getByText("Setiap 60 detik").waitFor();
            const old = await lab.locator("dd").nth(2).innerText();
            await lab.getByRole("button", { name: "Uji SNMP" }).click();
            await lab.getByText("Memeriksa…").waitFor();
            await lab
                .getByRole("button", { name: "Uji SNMP" })
                .waitFor({ timeout: 25000 });
            assert.notEqual(await lab.locator("dd").nth(2).innerText(), old);
        }
        await check("agents");
        await page.setViewportSize({ width: 320, height: 720 });
        await check("agents-mobile");
        await page.setViewportSize({ width: 1440, height: 900 });
    }
    await page.locator(".device-link").click();
    await page.locator(".pon").waitFor();
    await page.fill(".pon input", "ZTEG00000012");
    assert.equal(await page.locator(".port-card").count(), 1);
    await page.fill(".pon input", "");
    assert.equal(await page.locator(".port-card").count(), 2);
    await page.setViewportSize({ width: 320, height: 740 });
    await check("pon-mobile");
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.locator(".pon").scrollIntoViewIfNeeded();
    await check("pon");
    await page.locator(".toggle-list").click();
    assert.equal(await page.locator(".pon tbody tr").count(), 2);
    await page.locator(".pon a.bad").first().click();
    await page.locator("tbody code").first().waitFor();
    assert.equal(await page.locator("tbody tr").count(), 1);
    assert(await page.locator("select[aria-label=PON]").inputValue());
    await page.locator(".result-note .reset-link").click();
    await page.waitForURL(/\/onus$/);
    assert.equal(await page.locator("tbody tr").count(), 4);
    const toggle = page.locator(".filter-toggle");
    assert.equal(await toggle.getAttribute("aria-expanded"), "false");
    await toggle.click();
    await page.selectOption('select[aria-label="Gangguan terakhir"]', "los");

    await page.waitForURL(/last_down=los/);
    assert.equal(await page.locator("tbody tr").count(), 1);
    assert.match(await page.locator("td.last-down").innerText(), /LOS/);
    await toggle.click();
    assert.equal(await toggle.getAttribute("aria-expanded"), "false");
    await page.locator(".filter-active button").click();
    await page.waitForURL(/\/onus$/);
    assert.equal(await page.locator("tbody tr").count(), 4);
    await page.locator("nav a[href$='/alarms']").click();
    await page.getByText("Pusat alarm").first().waitFor();
    if (await page.locator(".incident").count()) {
        await page.locator(".incident").first().click();
        await check("alarms");
        await page.locator(".groups button").last().click();
        assert.equal(
            await page.locator(".incident .badge:not(.resolved)").count(),
            0,
        );
        await page.locator(".groups button").first().click();
        await page.fill(".queue-search", "zz-unmatched-alarm");
        await page.locator(".empty button").click();
        assert.equal(
            await page.locator(".incident[aria-pressed=true]").count(),
            1,
        );
        await page.fill(".queue-search", "Sleman");
        assert.equal(await page.locator(".incident").count(), 1);
        const name = (
            await page.locator(".incident b").first().innerText()
        ).split(" · ")[1];
        await page.fill(".queue-search", name);
        assert((await page.locator(".incident").count()) >= 1);
        await page.fill(".queue-search", "");
        if (process.env.TEST_ALARM_CONTROLS === "1") {
            const mute = page.getByRole("button", {
                name: "Bisukan",
                exact: true,
            });
            await mute.click();
            await page.fill("[aria-label=Alasan]", "Uji browser lab");
            await page
                .getByRole("button", { name: "Simpan", exact: true })
                .click();
            await page.locator(".confirm-dialog[open] button.primary").click();
            await page.getByRole("button", { name: "Batalkan bisu" }).click();
            await mute.waitFor();
        }
    }
    await page.setViewportSize({ width: 320, height: 740 });
    await check("alarms-mobile");
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.locator("nav a").first().click();
    await page.locator("a.issue").first().click();
    await page.locator("tbody code").first().waitFor();
    assert.equal(await page.locator("tbody tr").count(), 1);
    await page.click("[aria-label^=Tema]");
    await page.setViewportSize({ width: 320, height: 700 });
    await check("mobile");
    await page.locator("tbody code").first().click();
    await page.getByText("UUID").waitFor();
    await check("detail");
    await page.click(".back");
    await page.selectOption("select[aria-label=Status]", "online");
    await page.fill(".filter input", "ZTEG");
    await page.waitForURL(/q=ZTEG.*status=online/);
    await page.locator("td.online").first().waitFor();
    await toggle.click();
    const selectedOlt = await page
        .locator('.filter select[aria-label="OLT"] option')
        .nth(2)
        .getAttribute("value");
    await page.selectOption('.filter select[aria-label="OLT"]', { index: 2 });
    await page.waitForURL(
        (u) =>
            u.searchParams.get("olt_id") !== null &&
            u.searchParams.get("olt_id") !== "" &&
            u.searchParams.get("olt_id") === selectedOlt,
    );
    await page.selectOption('.filter select[aria-label="PON"]', { index: 1 });
    await page.waitForURL(/port_id=/);
    assert.equal(await page.locator("tbody tr").count(), 2);
    await page.click('[aria-label="EN · Ganti bahasa"]');
    await page.getByText("ONU monitoring").waitFor();
    await page.click("[aria-label=Logout]");
    await page.waitForURL(/login/);
    console.log("Browser flow passed");
} finally {
    await browser.close();
}

// Isolate the simulated CLI capabilities and intercept every write in this tab.
async function checkBulk(ctx, url) {
    const page = await ctx.newPage();
    page.setDefaultTimeout(6000);
    const sent = [];
    await page.route("**/*", async (route) => {
        const r = route.request();
        if (r.url().endsWith("/free-indices"))
            return route.fulfill({ json: { indices: [2, 6, 10, 12] } });
        if (r.method() !== "GET") {
            assert.equal(r.method(), "POST");
            const payload = r.postDataJSON();
            sent.push(payload);
            if (sent.length === 3)
                return route.fulfill({
                    status: 409,
                    json: { reason: "occupied" },
                });
            return route.fulfill({ json: { status: "sent" } });
        }
        if (r.headers()["x-inertia"] && r.url().includes("/onus")) {
            const response = await route.fetch();
            const json = await response.json();
            if (json.props.tenant)
                assert.equal(Boolean(json.props.tenant.simulation), true);
            json.props.onuControls = {
                [json.props.deviceId ?? json.props.page.data[0].binding.olt_id]:
                    { cli: true, admin: true },
            };
            return route.fulfill({ response, json });
        }
        return route.continue();
    });
    await page.goto(url);
    await page.locator(".port-card").first().click();
    await page.locator("thead .pick input").check();
    await page.locator(".bulk button").first().click();
    await page.locator(".batch select").selectOption({ index: 1 });
    await page.getByText("ID 6", { exact: true }).waitFor();
    assert(await page.locator(".batch footer .primary").isDisabled());
    await page.locator(".batch input").fill("SALIN 4");
    await page.locator(".batch footer .primary").click();
    await page.locator(".batch [role=alert]").waitFor();
    assert.deepEqual(
        sent.map((x) => x.index),
        [2, 6, 10],
    );
    assert.equal(new Set(sent.map((x) => x.source)).size, 3);
    assert.equal(new Set(sent.map((x) => x.request_id)).size, 3);
    await page.locator(".batch footer button").first().click();
    await page.locator(".bulk .remove").click();
    await page.locator(".batch input").fill("HAPUS 2");
    await page.locator(".batch footer .remove").click();
    await page
        .locator(".batch footer")
        .getByRole("button", { name: "Tutup", exact: true })
        .waitFor();
    assert.equal(sent.length, 5);
    assert(
        sent
            .slice(3)
            .every(
                (x) =>
                    x.action === "delete" &&
                    x.serial === x.delete_serial &&
                    x.binding_id &&
                    x.revision,
            ),
    );

    await page.close();
}
