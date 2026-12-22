// Browser-Test: App (Link- und Einmal-Kuvert), Empfänger, Status, Zurückziehen, Handy, Startseite.
// Aufruf über tests/run.sh. Screenshots landen in tests/.tmp/.
import { createRequire } from "node:module";
import assert from "node:assert/strict";
import path from "node:path";
import { readFileSync } from "node:fs";
import { fileURLToPath } from "node:url";

const require = createRequire(import.meta.url);
const { chromium } = require("playwright");
const BASE = process.env.KUVERT_BASE || "http://127.0.0.1:8099";
const OUT = path.join(path.dirname(fileURLToPath(import.meta.url)), ".tmp");

const browser = await chromium.launch();
const errors = [];
const watch = (page, name) => {
  page.on("pageerror", (e) => errors.push(`${name}: ${e.message}`));
  page.on("console", (m) => { if (m.type() === "error" && !/status of (400|403|409|410|429)|ERR_FAILED/.test(m.text())) errors.push(`${name} console: ${m.text()}`); });
};
const step = (s) => console.log("✓", s);
const context = async (opts) => {
  const ctx = await browser.newContext(opts);
  ctx.setDefaultTimeout(15000);
  await ctx.grantPermissions(["clipboard-read", "clipboard-write"], { origin: BASE });
  return ctx;
};
const open = async (ctx, url, name) => { const p = await ctx.newPage(); watch(p, name); await p.goto(url.startsWith("http") ? url : BASE + url); return p; };
const titleIs = (p, t) => p.waitForFunction((x) => document.getElementById("rTitle").textContent === x, t);
/* Einstellungen sind zugeklappt: vor dem Ausfüllen öffnen. */
const openSet = (p, id) => p.evaluate((x) => { document.getElementById(x).open = true; }, id);
const setPw = async (p, v) => { await openSet(p, "setPw"); await p.fill("#pw", v); };
/* Wählt „Nur einmal lesbar“ und wartet, bis die App die Server-Einstellungen kennt. */
const onceMode = async (p) => {
  await p.waitForFunction(() => document.querySelector('.mode button[data-mode="pro"]').getAttribute("aria-disabled") === "false");
  await p.click('.mode button[data-mode="pro"]');
  await p.waitForSelector("#setTtl", { state: "visible" });
};
const linkMode = (p) => p.click('.mode button[data-mode="free"]');
const sealOnce = async (p, msg, pw = "") => {
  const old = await p.textContent("#outLink");
  await p.fill("#msg", msg); await setPw(p, pw);
  await p.click("#sealBtn");
  await p.waitForFunction((o) => { const l = document.getElementById("outLink").textContent; return l && l !== o && /Einmal-Kuvert bereit/.test(document.getElementById("resultTitle").textContent); }, old);
  return p.textContent("#outLink");
};

try {
  const desk = await context({ viewport: { width: 1280, height: 900 } });
  const rcv = await context({ viewport: { width: 390, height: 844 } });
  const phone = await context({ viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true });

  /* ================= Content-Security-Policy ================= */
  const sec = await open(desk, "/app", "csp");
  const blocked = await sec.evaluate(async () => {
    const el = document.createElement("script"); el.textContent = "window.__fremd = 1"; document.body.append(el);
    let net = "offen"; try { await fetch("https://example.com/", { mode: "no-cors" }); } catch (e) { net = "blockiert"; }
    return { inline: window.__fremd === undefined, net };
  });
  assert.deepEqual(blocked, { inline: true, net: "blockiert" });
  errors.length = 0;   // die beiden Meldungen eben waren gewollt
  await sec.close();
  step("CSP: fremde Inline-Skripte und Verbindungen nach außen sind blockiert");

  /* ================= Link-Kuvert ================= */
  const ap = await open(desk, "/app", "app");
  assert.ok(await ap.isVisible("#resultEmpty"), "leerer Ergebnisbereich am Desktop");
  await ap.click("#sealBtn");
  await ap.waitForSelector("#formNote.err");
  assert.equal(await ap.getAttribute('.mode button[data-mode="pro"]', "aria-checked"), "true", "neue Besucher starten mit „Nur einmal lesbar“");
  await linkMode(ap);
  await ap.fill("#msg", "WLAN: Kekse123");
  await ap.click("#pwGen");
  const pw = await ap.inputValue("#pw");
  assert.match(pw, /^[a-z0-9]{4}-[a-z0-9]{4}-[a-z0-9]{4}$/, "erzeugtes Passwort");
  await ap.click("#sealBtn");
  await ap.waitForSelector("#resultFull", { state: "visible" });
  const freeLink = await ap.textContent("#outLink");
  assert.match(freeLink, /^http:\/\/127\.0\.0\.1:\d+\/#1[A-Za-z0-9_-]+$/);
  assert.equal(await ap.evaluate(() => navigator.clipboard.readText()), freeLink, "Link automatisch kopiert");
  assert.equal(await ap.textContent("#pwShow"), pw, "Passwort-Erinnerung");
  assert.equal(await ap.inputValue("#msg"), "", "Nachricht geleert");
  await ap.click("#qrBtn"); await ap.waitForSelector("#qr.show");
  await ap.screenshot({ path: path.join(OUT, "app-link.png") });
  const fr = await open(rcv, freeLink, "link-empfänger");
  await fr.fill("#rPass", pw); await fr.click("#rOpen");
  await fr.waitForSelector("#rReveal.shown");
  assert.equal(await fr.textContent("#rReveal"), "WLAN: Kekse123");
  step("Link-Kuvert: Passwort erzeugen, versiegeln, kopieren, QR, Empfänger entschlüsselt");

  /* ================= Einmal-Kuvert ================= */
  await ap.click("#newBtn");
  await onceMode(ap);
  const link = await sealOnce(ap, "Server-Passwort: hunter2", "kekse");
  assert.match(link, /\/pro\.html#p1\.[A-Za-z0-9_-]{22}\.[A-Za-z0-9_-]{43}$/);
  assert.ok(await ap.isVisible("#proStatus"));
  assert.ok(await ap.isVisible("#sentSec"), "Liste „Deine Einmal-Kuverts“");
  await ap.screenshot({ path: path.join(OUT, "app-einmal.png"), fullPage: true });

  const rp = await open(rcv, link, "empfänger");
  await rp.waitForSelector("#rPassBlock", { state: "visible" });
  await rp.fill("#rPass", "falsch"); await rp.click("#rOpen");
  await rp.waitForFunction(() => /Noch 4 Versuche/.test(document.getElementById("rNote").textContent));
  await rp.fill("#rPass", "kekse"); await rp.click("#rOpen");
  await rp.waitForSelector("#rRevealWrap", { state: "visible" });
  assert.equal(await rp.textContent("#rReveal"), "Server-Passwort: hunter2");
  assert.equal(new URL(rp.url()).hash, "", "Schlüssel aus der Adresszeile entfernt");
  await rp.screenshot({ path: path.join(OUT, "empfaenger.png") });
  const rp2 = await open(rcv, link, "empfänger-2");
  await titleIs(rp2, "Bereits geöffnet");
  step("Einmal-Kuvert ohne Lizenz: falsches Passwort, öffnen, zweites Öffnen „Bereits geöffnet“");

  await ap.click("#newBtn");
  const lost = await sealOnce(ap, "nicht verloren");
  const lp = await rcv.newPage(); watch(lp, "funkloch");
  let cut = true;
  await lp.route("**/api/index.php?a=read", async (r) => { if (!cut) return r.continue(); cut = false; await r.fetch(); await r.abort(); });
  await lp.goto(lost);
  await lp.click("#rOpenNoPass");
  await lp.waitForFunction(() => /nicht verloren/.test(document.getElementById("rNote").textContent));
  await titleIs(await open(rcv, lost, "fremder-tab"), "Bereits geöffnet");
  await lp.reload();
  await titleIs(lp, "Beim Öffnen unterbrochen");
  await lp.click("#rOpenNoPass");
  await lp.waitForSelector("#rRevealWrap", { state: "visible" });
  assert.equal(await lp.textContent("#rReveal"), "nicht verloren");
  await lp.waitForFunction(() => /ist vom Server gelöscht/.test(document.getElementById("rSub").textContent));
  step("Funkloch beim Öffnen: Nachricht bleibt für diesen Tab abrufbar, für andere nicht");

  await ap.click("#sentRefresh");
  await ap.waitForFunction(() => /Geöffnet am/.test(document.getElementById("liveText").textContent) && /Geöffnet am/.test(document.getElementById("sentList").textContent));
  await ap.click("#copyStatus");
  const stp = await open(desk, await ap.evaluate(() => navigator.clipboard.readText()), "status");
  await titleIs(stp, "Bereits geöffnet");
  step("Absender: „Geöffnet am …“ in App und Status-Link");

  await ap.click("#newBtn");
  const link2 = await sealOnce(ap, "wird zurückgezogen");
  ap.once("dialog", (d) => d.accept());
  await ap.click("#sentList .sent-row:first-child .acts button:nth-child(2)");
  await ap.waitForFunction(() => /zurückgezogen/.test(document.getElementById("sentList").textContent));
  await titleIs(await open(rcv, link2, "empfänger-3"), "Zurückgezogen");
  step("Zurückziehen: Empfänger sieht „Zurückgezogen“");

  /* ================= Meldung per E-Mail ================= */
  const ml = await open(await context({ viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true }), "/app", "mail");
  await onceMode(ml);
  assert.equal(await ml.isChecked("#mailOn"), false, "standardmäßig aus");
  await openSet(ml, "setNotify");
  await ml.check("#mailOn");
  await ml.fill("#msg", "mit Meldung");
  await ml.click("#sealBtn");
  await ml.waitForFunction(() => /Bestätige zuerst/.test(document.getElementById("formNote").textContent));
  await ml.fill("#mailAddr", "ich@example.test"); await ml.click("#mailSend");
  await ml.waitForSelector("#mailStep2", { state: "visible" });
  await ml.screenshot({ path: path.join(OUT, "mail-code.png"), fullPage: true });
  const mailLog = () => readFileSync(path.join(OUT, "../../api/_data/mail.log"), "utf8");
  await ml.fill("#mailCode", "12"); await ml.click("#mailCheck");
  await ml.waitForFunction(() => /6 Ziffern/.test(document.getElementById("mailNote").textContent));
  await ml.fill("#mailCode", mailLog().match(/To: ich@example\.test\tSubject: (\d{6})/)[1]); await ml.click("#mailCheck");
  await ml.waitForFunction(() => /ich@example\.test/.test(document.getElementById("mailTo").textContent) && document.getElementById("mailSet").hidden);
  assert.equal(await ml.textContent("#formNote"), "", "alter Hinweis ist weg");
  await ml.screenshot({ path: path.join(OUT, "mail-fertig.png"), fullPage: true });
  const mailLink = await sealOnce(ml, "mit Meldung");
  const mr = await open(rcv, mailLink, "mail-empfänger");
  await mr.click("#rOpenNoPass"); await mr.waitForSelector("#rRevealWrap", { state: "visible" });
  await mr.waitForTimeout(400);
  assert.match(mailLog(), /To: ich@example\.test\tSubject: Dein Kuvert wurde geöffnet/);
  await ml.reload(); await onceMode(ml);
  assert.match(await ml.textContent("#mailTo"), /ich@example\.test/, "Adresse bleibt bestätigt");
  assert.equal(await ml.textContent("#notifyVal"), "E-Mail", "letzte Wahl gemerkt, auch zugeklappt sichtbar");
  await openSet(ml, "setTtl"); await ml.click('#ttl [data-ttl="604800"]');
  assert.equal(await ml.textContent("#ttlVal"), "7 Tagen");
  await ml.reload(); await onceMode(ml);
  assert.equal(await ml.textContent("#ttlVal"), "7 Tagen", "Ablaufzeit gemerkt");
  await sealOnce(ml, "sieben Tage");
  const span = await ml.evaluate(() => { const x = JSON.parse(localStorage.getItem("kuvert-pro-sent"))[0]; return x.e - x.c; });
  assert.equal(span, 604800, "gewählte Ablaufzeit gilt");
  await ml.click("#sheetClose"); await openSet(ml, "setNotify");
  await ml.click("#mailForget");
  assert.equal(await ml.evaluate(() => localStorage.getItem("kuvert-mail")), null);
  step("E-Mail-Meldung: Code anfordern, bestätigen, Mail beim Öffnen, Adresse vergessen");

  /* ================= Rückmeldungen in der App ================= */
  const fb = await open(await context({ viewport: { width: 1280, height: 900 } }), "/app", "rückmeldungen");
  await linkMode(fb); await fb.fill("#msg", "x");
  assert.equal(await fb.textContent("#actionHint"), "Ohne Passwort nicht verschlüsselt, nur kodiert");
  assert.doesNotMatch(await fb.textContent("#sealBtn"), /Versiegeln/, "ohne Passwort kein „Versiegeln“");
  await fb.fill("#pw", "kekse");
  assert.match(await fb.textContent("#actionHint"), /^Verschlüsselt/);
  assert.equal(await fb.textContent("#pwVal"), "gesetzt");
  await onceMode(fb);
  await fb.route("**/api/index.php?a=create", (r) => r.fulfill({ status: 429, contentType: "application/json", body: JSON.stringify({ error: { code: "quota_exceeded", message: "Tageslimit erreicht (50 Kuverts pro Tag)." } }) }));
  await fb.click("#sealBtn");
  await fb.waitForFunction(() => /Tageslimit/.test(document.getElementById("formNote").textContent) && !document.getElementById("sealBtn").disabled);
  assert.ok(await fb.isVisible("#formNote"), "Fehlermeldung bleibt stehen");
  assert.equal(await fb.inputValue("#msg"), "x", "Text bleibt bei Fehlern erhalten");
  await fb.fill("#msg", "a".repeat(5000));
  await fb.focus('.mode button[data-mode="pro"]'); await fb.keyboard.press("ArrowRight");
  assert.equal(await fb.getAttribute('.mode button[data-mode="free"]', "aria-checked"), "true", "Pfeiltaste wechselt die Art");
  assert.match(await fb.textContent("#formNote"), /Zu lang: 5\.000 von 900/);
  await fb.click("#sealBtn");
  assert.ok(await fb.isVisible("#resultEmpty"), "zu langer Text ergibt keinen Link");
  await fb.fill("#msg", "ä".repeat(900)); await fb.click("#sealBtn");
  await fb.waitForSelector("#longNote", { state: "visible" });
  step("Rückmeldungen: Fehler bleiben sichtbar, ehrlich ohne Passwort, Längenprüfung, Pfeiltasten");

  /* ================= Handy ================= */
  const mp = await open(phone, "/app", "app-handy");
  const bar = await mp.$eval(".app-actions", (el) => ({ bottom: Math.round(el.getBoundingClientRect().bottom), pos: getComputedStyle(el).position }));
  assert.equal(bar.pos, "fixed"); assert.ok(bar.bottom >= 840, "Aktionsleiste unten am Daumen");
  assert.equal(await mp.isVisible("#resultCard"), false, "Ergebnis erst nach dem Versiegeln");
  const fits = await mp.evaluate(() => document.getElementById("setNotify").getBoundingClientRect().bottom <= document.querySelector(".app-actions").getBoundingClientRect().top);
  assert.ok(fits, "alle Einstellungen ohne Scrollen sichtbar");
  await mp.fill("#msg", "Zeile\n".repeat(9));
  assert.ok(await mp.evaluate(() => { const t = document.getElementById("msg"); return t.scrollHeight <= t.clientHeight + 1; }), "Textfeld wächst mit");
  await mp.fill("#msg", "Handy-Test"); await mp.click("#sealBtn");
  await mp.waitForSelector("#resultCard.show");
  await mp.screenshot({ path: path.join(OUT, "handy-ergebnis.png") });
  const inSheet = () => mp.evaluate(() => !!document.activeElement.closest("#resultCard"));
  assert.ok(await inSheet(), "Fokus springt ins Blatt");
  assert.equal(await mp.getAttribute("#resultCard", "aria-modal"), "true");
  for (let i = 0; i < 12; i++) { await mp.keyboard.press("Tab"); assert.ok(await mp.evaluate(() => document.activeElement === document.body || !!document.activeElement.closest("#resultCard")), "Tab bleibt im Blatt"); }
  await mp.click("#sheetClose");
  await mp.waitForSelector("#resultCard", { state: "hidden" });
  assert.equal(await mp.evaluate(() => document.activeElement.id), "sealBtn", "Fokus kehrt zurück");
  await mp.fill("#msg", "bedienbar");
  assert.ok((await mp.evaluate(() => document.documentElement.scrollWidth - innerWidth)) <= 0, "kein Querscrollen");
  step("App Handy: Aktionsleiste unten, Ergebnis als Blatt, schließbar");

  /* ================= Startseite ================= */
  const hp = await open(desk, "/index.html", "start");
  await hp.fill("#secret", "hallo"); await hp.fill("#pass", "geheim");
  await hp.waitForFunction(() => document.getElementById("blob").textContent.startsWith("1"));
  const plain = await open(rcv, "/index.html#0" + Buffer.from("hallo welt").toString("base64url"), "start-offen");
  await plain.waitForSelector("#rReveal.shown");
  assert.equal(await plain.textContent("#rReveal"), "hallo welt");
  const anchor = await open(rcv, "/index.html#faq", "anker");
  assert.equal(await anchor.evaluate(() => document.body.classList.contains("recipient")), false);
  const ph = await open(phone, "/index.html", "start-handy");
  assert.ok(await ph.isVisible(".nav-cta"), "„Schreiben“ auch auf dem Handy sichtbar");
  await ph.click(".menu-btn");
  await ph.waitForSelector("#mobileMenu", { state: "visible" });
  const before = await ph.getAttribute("html", "data-theme");
  await ph.click("#mobileMenu .menu-theme");
  assert.notEqual(await ph.getAttribute("html", "data-theme"), before, "Umschalter im Menü wechselt das Farbschema");
  assert.ok(await ph.isVisible("#mobileMenu"), "Menü bleibt beim Umschalten offen");
  await ph.click("#mobileMenu a[href='#varianten']");
  await ph.waitForSelector("#mobileMenu", { state: "hidden" });
  step("Startseite: Werkzeug, alte Links (#0/#1), Sprungmarken, Handy-Menü mit Farbschema");

  /* ================= Barrierefreiheit (axe-core) ================= */
  let axe = null;
  try { axe = require.resolve("axe-core/axe.min.js"); } catch (_) { console.log("– axe-core nicht installiert, Prüfung übersprungen"); }
  if (axe) {
    const pages = ["/index.html", "/app?mode=pro", "/pro.html", "/datenschutz.html", "/impressum.html", "/nutzungsbedingungen.html", "/ratgeber.html",
                   "/privnote-alternative.html", "/404.html", freeLink, lost];
    for (const theme of ["light", "dark"]) {
      const ax = await context({ viewport: { width: 390, height: 844 }, reducedMotion: "reduce", bypassCSP: true });
      await ax.addInitScript((t) => localStorage.setItem("kuvert-theme", t), theme);
      for (const url of pages) {
        const p = await open(ax, url, "axe " + url.split("#")[0]);
        await p.evaluate(() => document.querySelectorAll(".reveal-up").forEach((e) => e.classList.add("in")));
        await p.waitForTimeout(500);
        await p.addScriptTag({ path: axe });
        const bad = await p.evaluate(async () => (await window.axe.run(document, { runOnly: ["wcag2a", "wcag2aa", "wcag21aa", "wcag22aa", "best-practice"] }))
          .violations.map((v) => v.id + ": " + v.nodes.slice(0, 3).map((n) => n.target.join(" ")).join(", ")));
        assert.deepEqual(bad, [], `Barrierefreiheit ${theme} ${url.split("#")[0]}`);
        await p.close();
      }
      await ax.close();
    }
    step("Barrierefreiheit: keine Verstöße auf " + pages.length + " Ansichten, hell und dunkel");
  }

  assert.deepEqual(errors, [], "keine JS-Fehler");
  console.log("\nE2E: alles grün");
} catch (e) {
  console.error("E2E FEHLER:", e.stack || e.message, errors);
  for (const ctx of browser.contexts()) for (const pg of ctx.pages()) {
    try { await pg.screenshot({ path: path.join(OUT, "fail-" + Math.random().toString(36).slice(2, 6) + ".png") }); console.error(" Seite:", pg.url().split("#")[0]); } catch (_) {}
  }
  process.exitCode = 1;
} finally {
  await browser.close();
}
