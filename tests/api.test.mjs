// API-Test: echter Krypto-Ablauf (pro-crypto.js) gegen den laufenden PHP-Server.
// Aufruf über tests/run.sh (startet den Server).
import { test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync, existsSync } from "node:fs";
import { fileURLToPath } from "node:url";
import path from "node:path";

const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
await import(path.join(root, "pro-crypto.js"));
const C = globalThis.KuvertCrypto;

const BASE = process.env.KUVERT_BASE || "http://127.0.0.1:8099";
const API = BASE + "/api/index.php";

async function call(action, body, headers = {}) {
  const res = await fetch(API + "?a=" + action, {
    method: body ? "POST" : "GET",
    headers: { "Content-Type": "application/json", ...headers },
    body: body ? JSON.stringify(body) : undefined,
  });
  return { status: res.status, data: await res.json() };
}

async function create(text, pass, extra = {}) {
  const s = await C.seal(text, pass);
  const r = await call("create", {
    ciphertext: s.ciphertext, authHash: s.authHash, statusHash: s.statusHash,
    hasPassword: s.hasPassword, ttl: 3600, ...extra,
  });
  assert.equal(r.status, 200, JSON.stringify(r.data));
  return { ...s, id: r.data.id, res: r.data };
}

test("config ist öffentlich", async () => {
  const r = await call("config");
  assert.equal(r.status, 200);
  assert.ok(Array.isArray(r.data.ttlOptions));
});

test("API verrät die PHP-Version nicht", async () => {
  const res = await fetch(API + "?a=config");
  assert.equal(res.headers.get("x-powered-by"), null);
});

test("Lizenz- und Team-Funktionen gibt es nicht mehr", async () => {
  for (const a of ["license", "deactivate", "inquiry"]) assert.equal((await call(a, { key: "x" })).status, 404, a);
  const cfg = (await call("config")).data;
  for (const k of ["buyUrl", "manageUrl", "priceLabel", "launched"]) assert.ok(!(k in cfg), k);
});

test("ohne Passwort: einmal lesen, dann weg", async () => {
  const m = await create("Hallo Welt – äöü 🔐", "");
  const peek = await call("peek", { id: m.id });
  assert.deepEqual([peek.data.state, peek.data.hasPassword], ["waiting", false]);

  const k = await C.unlock(m.key, "");
  const r1 = await call("read", { id: m.id, token: k.token });
  assert.equal(r1.status, 200);
  assert.equal(await C.open(r1.data.ciphertext, k.encKey), "Hallo Welt – äöü 🔐");

  const r2 = await call("read", { id: m.id, token: k.token });
  assert.equal(r2.status, 410);
  assert.equal(r2.data.error.status.state, "read");

  const st = await call("status", { id: m.id, statusToken: m.statusToken });
  assert.equal(st.data.state, "read");
  assert.ok(st.data.readAt > 0);
});

test("mit Passwort: falsches Passwort gibt nichts heraus, richtiges schon", async () => {
  const m = await create("geheim", "kekse");
  const wrong = await C.unlock(m.key, "falsch");
  const w = await call("read", { id: m.id, token: wrong.token });
  assert.equal(w.status, 403);
  assert.equal(w.data.error.attemptsLeft, 4);
  assert.equal(w.data.ciphertext, undefined);

  const right = await C.unlock(m.key, "kekse");
  const r = await call("read", { id: m.id, token: right.token });
  assert.equal(r.status, 200);
  assert.equal(await C.open(r.data.ciphertext, right.encKey), "geheim");
});

test("5 falsche Passwörter vernichten die Nachricht", async () => {
  const m = await create("weg damit", "richtig");
  const wrong = await C.unlock(m.key, "falsch");
  let last;
  for (let i = 0; i < 5; i++) last = await call("read", { id: m.id, token: wrong.token });
  assert.equal(last.status, 410);
  assert.equal(last.data.error.code, "destroyed");
  const right = await C.unlock(m.key, "richtig");
  assert.equal((await call("read", { id: m.id, token: right.token })).status, 410);
  assert.equal((await call("status", { id: m.id, statusToken: m.statusToken })).data.state, "destroyed");
});

test("Status-Link braucht das richtige Token; Zurückziehen funktioniert", async () => {
  const m = await create("zurück", "");
  const other = (await C.seal("y", "")).statusToken;
  assert.equal((await call("status", { id: m.id, statusToken: other })).status, 403);
  const rv = await call("revoke", { id: m.id, statusToken: m.statusToken });
  assert.equal(rv.data.state, "revoked");
  const k = await C.unlock(m.key, "");
  assert.equal((await call("read", { id: m.id, token: k.token })).status, 410);
});

test("gleichzeitiges Lesen: nur einer bekommt den Inhalt", async () => {
  const m = await create("nur einmal", "");
  const k = await C.unlock(m.key, "");
  const results = await Promise.all(Array.from({ length: 6 }, () => call("read", { id: m.id, token: k.token })));
  assert.equal(results.filter((r) => r.status === 200).length, 1);
});

const LOG = path.join(root, "api/_data/mail.log");
const mails = (to) => (existsSync(LOG) ? readFileSync(LOG, "utf8") : "").split("\n---\n").filter((m) => m.includes(`To: ${to}\t`));
async function confirmMail(email) {
  const r = await call("mailcode", { email });
  assert.equal(r.status, 200, JSON.stringify(r.data));
  assert.ok(!JSON.stringify(r.data).includes(mails(email).at(-1).match(/(\d{6}) ist dein/)[1]), "Antwort verrät den Code nicht");
  return { ...r.data, email, code: mails(email).at(-1).match(/(\d{6}) ist dein/)[1] };
}

test("E-Mail-Meldung: nur an bestätigte Adressen, danach ist die Adresse weg", async () => {
  assert.equal((await call("config")).data.mail, true);
  const s = await C.seal("x", "");
  const base = { ciphertext: s.ciphertext, authHash: s.authHash, statusHash: s.statusHash, ttl: 3600 };
  for (const notifyToken of [undefined, "", "nope", "9999999999." + "a".repeat(64)]) {
    const r = await call("create", { ...base, notifyEmail: "opfer@example.test", notifyToken });
    assert.equal(r.data.error?.code, "mail_unverified");
  }
  assert.equal(mails("opfer@example.test").length, 0);

  const c = await confirmMail("Absender@example.test");
  const { token } = (await call("mailverify", c)).data;
  const m = await create("mit mail", "", { notifyEmail: "absender@example.test", notifyToken: token });
  assert.equal(m.res.notify, true);
  assert.equal((await call("create", { ...base, notifyEmail: "opfer@example.test", notifyToken: token })).status, 403, "Token gilt nur für eine Adresse");
  const k = await C.unlock(m.key, "");
  assert.equal((await call("read", { id: m.id, token: k.token })).status, 200);
  await new Promise((r) => setTimeout(r, 300));
  const got = mails("absender@example.test");
  assert.equal(got.length, 1);
  assert.match(got[0], /Dein Kuvert wurde geöffnet/);
  assert.doesNotMatch(got[0], /mit mail/);
  assert.equal((await call("status", { id: m.id, statusToken: m.statusToken })).data.notify, false);
});

test("Bestätigungscode: Raten, Fälschen und Fluten geht nicht", async () => {
  const c = await confirmMail("raten@example.test");
  const wrong = c.code === "000000" ? "111111" : "000000";
  assert.equal((await call("mailverify", { ...c, email: "fremd@example.test" })).status, 403);
  assert.equal((await call("mailverify", { ...c, expires: c.expires - 1 })).status, 403);
  assert.equal((await call("mailverify", { ...c, expires: c.expires + 86400 })).status, 410);
  for (let i = 0; i < 5; i++) assert.equal((await call("mailverify", { ...c, code: wrong, signature: String(i).repeat(64) })).data.error.code, "code_wrong");
  assert.equal((await call("mailverify", c)).data.error.code, "code_expired", "nach 5 Fehlern hilft auch der richtige Code nicht");
  for (const e of ["raten+a@example.test", "RATEN@example.test"]) assert.equal((await call("mailcode", { email: e })).status, 200);
  assert.equal((await call("mailcode", { email: "raten+b@example.test" })).data.error.code, "mail_limit");
  for (const e of ["kein-at", "a@b.test\r\nBcc: x@y.test", ""]) assert.equal((await call("mailcode", { email: e })).status, 400);
});

test("Verbindungsabbruch: derselbe Browser darf noch einmal abholen, andere nicht", async () => {
  const m = await create("nicht verlieren", "");
  const k = await C.unlock(m.key, "");
  const claim = C.newToken();
  assert.equal((await call("read", { id: m.id, token: k.token, claim })).status, 200);   // Antwort ging unterwegs verloren
  assert.equal((await call("read", { id: m.id, token: k.token, claim: C.newToken() })).status, 410, "fremder Browser");
  assert.equal((await call("read", { id: m.id, token: k.token })).status, 410, "ohne claim");
  const wrong = await C.unlock(m.key, "x");
  assert.equal((await call("read", { id: m.id, token: wrong.token, claim })).status, 410, "falsches Token");
  const again = await call("read", { id: m.id, token: k.token, claim });
  assert.equal(again.status, 200);
  assert.equal(await C.open(again.data.ciphertext, k.encKey), "nicht verlieren");
  // Fremde Bestätigung löscht nichts, die eigene sofort
  await call("ack", { id: m.id, claim: C.newToken() });
  assert.equal((await call("read", { id: m.id, token: k.token, claim })).status, 200);
  assert.equal((await call("ack", { id: m.id, claim })).status, 200);
  assert.equal((await call("read", { id: m.id, token: k.token, claim })).status, 410, "nach Bestätigung endgültig weg");
  assert.equal((await call("status", { id: m.id, statusToken: m.statusToken })).data.state, "read");
});

test("Gleichzeitiges Raten: nie mehr als 5 Passwörter werden geprüft", async () => {
  const m = await create("geheim", "richtig");
  const guesses = await Promise.all(Array.from({ length: 25 }, () => call("read", { id: m.id, token: C.newToken() })));
  const codes = guesses.map((g) => g.data.error.code);
  assert.equal(codes.filter((c) => c === "wrong_password").length, 4);
  assert.equal(codes.filter((c) => c === "destroyed").length, 1);
  assert.equal(codes.filter((c) => c === "gone").length, 20);
});

test("Umlaute im Passwort: beide Unicode-Schreibweisen öffnen", async () => {
  await import(path.join(root, "free-crypto.js"));
  const F = globalThis.KuvertFree, nfc = "Grün".normalize("NFC"), nfd = "Grün".normalize("NFD");
  for (const [a, b] of [[nfc, nfd], [nfd, nfc]]) assert.equal((await F.readBlob(await F.buildBlob("hi", a), b)).text, "hi");
  await assert.rejects(F.readBlob(await F.buildBlob("hi", nfc), "Grun"));
  const m = await create("hi", nfd);
  const k = await C.unlock(m.key, C.passVariants(nfd)[0]);
  assert.equal(k.token, (await C.unlock(m.key, nfc)).token);
  assert.equal((await call("read", { id: m.id, token: k.token })).status, 200);
});

test("Eingaben werden geprüft", async () => {
  const s = await C.seal("x", "");
  const base = { ciphertext: s.ciphertext, authHash: s.authHash, statusHash: s.statusHash, ttl: 3600 };
  assert.equal((await call("create", { ...base, ttl: 99 })).status, 400);
  assert.equal((await call("create", { ...base, authHash: "nope" })).status, 400);
  assert.equal((await call("peek", { id: "../../etc/passwd" })).status, 400);
  assert.equal((await call("peek", { id: "AAAAAAAAAAAAAAAAAAAAAA" })).data.state, "unknown");
  assert.equal((await call("nope")).status, 404);
  const big = "A".repeat(200000);
  assert.equal((await call("create", { ...base, ciphertext: big })).status, 413);
});
