import { chromium } from "playwright";
// Run only on an isolated, freshly seeded server.
import assert from "node:assert/strict";
const port = Number(process.env.KV_TEMP_PORT);
assert(port > 0 && port < 65536 && port !== 8181 && process.env.LAB_PASSWORD);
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
    await page.goto("http://127.0.0.1:" + port + "/login");
    await page.setViewportSize({ width: 320, height: 700 });
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.fill("input[type=email]", "noc@example.test");
    await page.fill("input[type=password]", process.env.LAB_PASSWORD);
    await page.click("button.primary");
    await page.getByText("Ringkasan jaringan").waitFor();
    const root = page.url().replace(/\/$/, "");
    await page.goto(root + "/roles");
    const panel = page.locator(".management");
    await page.locator(".heading-actions .primary").click();
    await panel.locator("form input").first().fill("NOC");
    await panel.locator("form .primary").click();
    await panel.getByText("NOC", { exact: true }).waitFor();
    await page.goto(root + "/users");
    await page.locator(".heading-actions .primary").click();
    await panel.locator("form input").first().fill("Sinta");
    await panel.locator("input[type=email]").fill("sinta@example.test");
    await panel.locator("input[type=password]").fill("testaccount-only-1234");
    await panel.locator("select").selectOption({ label: "NOC" });
    await panel.locator("input[type=checkbox]").first().check();
    await panel.locator("form .primary").click();
    await panel.getByText("Sinta", { exact: true }).waitFor();
    await page.goto(root + "/settings");
    await panel.locator("input[type=number]").fill("4");
    await Promise.all([
        page.waitForNavigation(),
        panel.locator(".primary").click(),
    ]);
    await panel.locator("input[type=number]").waitFor();
    assert.equal(await panel.locator("input[type=number]").inputValue(), "4");
    await page.goto(root + "/reports");
    await panel.locator("select").first().selectOption("onus");
    const olt = panel.locator("select").nth(1);
    const pon = panel.locator("select").nth(2);
    await olt.selectOption({ index: 1 });
    await pon.selectOption({ index: 1 });
    const portId = await pon.inputValue();
    await panel
        .locator('a.download[href*="' + portId + '"]')
        .first()
        .waitFor();
    for (const ext of ["CSV", "XLSX", "PDF"]) {
        const [dl] = await Promise.all([
            page.waitForEvent("download"),
            panel.getByText(ext, { exact: true }).click(),
        ]);
        assert.equal(await dl.failure(), null);
        assert(dl.suggestedFilename().endsWith("." + ext.toLowerCase()));
    }
    await panel.locator("select").first().selectOption("ports");
    await panel.locator("table.ports").waitFor();
    assert.equal(await panel.locator("tbody tr").count(), 1);
    await olt.selectOption({ index: 2 });
    assert.equal(await pon.inputValue(), "");
    assert.equal(
        await pon.locator('option[value="' + portId + '"]').count(),
        0,
    );
    await page.setViewportSize({ width: 360, height: 800 });
    await page.locator(".more-nav").click();
    await page.locator('.tool-menu a[href$="/audit"]').click();
    await panel.getByText("users.create").waitFor();
    console.log("Browser CRUD passed");
} finally {
    await browser.close();
}
