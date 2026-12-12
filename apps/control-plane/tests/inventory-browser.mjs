// Run against a disposable, freshly seeded local database only.
import { chromium } from "playwright";
import { AxeBuilder } from "@axe-core/playwright";
import assert from "node:assert/strict";
assert(process.env.KV_TEMP_PORT && process.env.LAB_PASSWORD);
const browser = await chromium.launch();
try {
    const ctx = await browser.newContext({
        viewport: { width: 1366, height: 768 },
    });
    const page = await ctx.newPage();
    page.setDefaultTimeout(6000);
    page.on("pageerror", (e) => console.error(e));
    const modal = page.locator(".inventory-modal");
    const fill = (key, value) =>
        modal.locator('[name="' + key + '"]').fill(value);
    const save = async () => {
        await modal.locator("button.primary").click();
        await modal.waitFor({ state: "hidden" });
    };
    async function inspect(label) {
        await page.locator("#nprogress").waitFor({ state: "detached" });
        await page.screenshot({ path: "/tmp/kv-" + label + ".png" });
        assert(
            await page.evaluate(() => document.body.scrollWidth <= innerWidth),
        );
        const report = await new AxeBuilder({ page })
            .withTags(["wcag2a", "wcag2aa", "wcag21aa", "wcag22aa"])
            .analyze();
        assert.deepEqual(
            report.violations.map((v) => [v.id, v.nodes.map((n) => n.target)]),
            [],
        );
    }
    await page.goto(
        "http://127.0.0.1:" + Number(process.env.KV_TEMP_PORT) + "/login",
    );
    await page.fill("input[type=email]", "noc@example.test");
    await page.fill("input[type=password]", process.env.LAB_PASSWORD);
    await page.click("button.primary");
    await page.locator('nav a[href$="/olts"]').click();
    await page.click(".new-olt");
    await fill("name", "OLT-DEMO");

    await modal.locator('[name="model"]').selectOption("C300");
    await fill("chassis_serial", "DEMO-001");
    await fill("rack", "Rak A · 02");
    await inspect("olt-create");
    await save();
    await page.locator(".edit-olt").click();
    await fill("name", "OLT-DEMO-02");
    await fill("firmware", "Lab");
    await save();
    await page.getByRole("heading", { name: "OLT-DEMO-02" }).waitFor();
    await page.locator(".device-link").click();
    await page.locator(".pon").waitFor();
    assert.equal(await page.locator(".add-ports").count(), 0);
    await page.locator('nav a[href$="/olts"]').click();
    await page
        .locator(".inventory .device")
        .filter({ hasText: "OLT-SLEMAN" })
        .click();
    await page.locator(".device-link").click();
    await page.locator(".port-card").first().waitFor();
    assert.equal(await page.locator(".port-card").count(), 2);
    await page.locator(".port-edit").first().click();
    await fill("description", "Area Timur");
    await save();
    await page.fill(".pon input", "timur");
    assert.equal(await page.locator(".port-card").count(), 1);
    await page.locator(".device-link").click();
    await page.locator(".slot a").first().waitFor();
    assert.equal(await page.locator(".slot a").count(), 2);
    assert.equal(await page.locator(".inventory-history > div").count(), 1);
    await page.mouse.move(0, 0);
    await inspect("slots");
    await page.setViewportSize({ width: 320, height: 740 });
    await page.locator(".slots").scrollIntoViewIfNeeded();
    await inspect("slots-mobile");
    await page.locator(".slot a").first().click();
    await page.locator("tbody code").first().waitFor();
    console.log("Inventory browser flow passed");
} finally {
    await browser.close();
}
