/* Kuvert Pro – Pro-Seite (pro.html): Erklärung & Kauf, Empfänger-Ansicht (#p1…) und Status-Ansicht (#s1…).
   Geschrieben wird in der App (app.html). Gemeinsame Logik: pro-core.js (KuvertPro). */
(function () {
  "use strict";

  if (location.protocol === "http:" && location.hostname !== "localhost" && location.hostname !== "127.0.0.1") {
    location.replace("https://" + location.host + location.pathname + location.search + location.hash);
    return;
  }

  // Rückkehr vom Polar-Checkout → direkt in die App zur Schlüsseleingabe
  if (/[?&]checkout_id=/.test(location.search)) {
    location.replace(new URL("app", location.href).toString().split("?")[0] + location.search);
    return;
  }

  const C = window.KuvertCrypto, P = window.KuvertPro;
  const $ = (id) => document.getElementById(id);
  const { fmt, api, copy, toast, note } = P;

  /* ---------------- Erklärseite ---------------- */
  async function initMarketing() {
    // Einmal-Kuverts sind kostenlos: kein Kauf, keine Lizenz.
    $("heroSoon").hidden = false;
    $("heroLive").hidden = true;
  }

  /* ---------------- recipient & status card ---------------- */
  const R = {
    eyebrow: $("rEyebrow"), wax: $("rWax"), title: $("rTitle"), sub: $("rSub"), once: $("rOnce"),
    passBlock: $("rPassBlock"), pass: $("rPass"), open: $("rOpen"), openBlock: $("rOpenBlock"), openNoPass: $("rOpenNoPass"),
    revealWrap: $("rRevealWrap"), reveal: $("rReveal"), note: $("rNote"), meta: $("rMeta"), warn: $("rWarn"),
    after: $("rAfter"), copy: $("rCopy"), foot: $("rFootText"),
  };
  function cardHide() {
    [R.once, R.passBlock, R.openBlock, R.revealWrap, R.warn].forEach((e) => (e.style.display = "none"));
    R.after.style.display = "none"; R.meta.textContent = "";
  }
  function cardGone(st, forSender) {
    cardHide();
    R.wax.classList.remove("open"); R.wax.classList.add("gone");
    const t = {
      read: ["Bereits geöffnet", "Dieses Kuvert wurde am " + fmt(st.readAt) + " geöffnet und danach gelöscht."],
      expired: ["Abgelaufen", "Dieses Kuvert wurde nicht rechtzeitig geöffnet und ist gelöscht."],
      revoked: ["Zurückgezogen", forSender ? "Du hast dieses Kuvert zurückgezogen." : "Der Absender hat dieses Kuvert zurückgezogen."],
      destroyed: ["Vernichtet", "Nach zu vielen falschen Passwörtern wurde dieses Kuvert zur Sicherheit gelöscht."],
    }[st.state] || ["Nicht gefunden", "Dieses Kuvert gibt es nicht (mehr). Vielleicht ist der Link unvollständig, oder es wurde vor über einer Woche geöffnet."];
    R.title.textContent = t[0]; R.sub.textContent = t[1];
    if (st.state === "read" && !forSender) {
      R.warn.style.display = "";
      R.warn.textContent = "Warst du das nicht? Dann hat jemand anderes den Link zuerst benutzt. Sag dem Absender Bescheid, damit er das Geheimnis (z. B. ein Passwort) ändert.";
    }
    if (st.state === "read" && forSender) R.wax.classList.replace("gone", "open");
  }

  const tab = {
    get(k) { try { return sessionStorage.getItem(k) || ""; } catch (e) { return ""; } },
    set(k, v) { try { sessionStorage.setItem(k, v); } catch (e) {} },
    del(k) { try { sessionStorage.removeItem(k); } catch (e) {} },
  };
  /* Empfang bestätigen, damit der Server den Chiffretext sofort löscht. */
  async function confirmRead(id, claim) {
    for (let i = 0; i < 3; i++) {
      try { await api("ack", { id, claim }); return true; }
      catch (e) { await new Promise((r) => setTimeout(r, 1500 * (i + 1))); }
    }
    return false;
  }

  async function initRecipient(id, key) {
    document.body.classList.add("recipient");
    let st;
    try { st = await api("peek", { id }); }
    catch (e) { R.title.textContent = "Server nicht erreichbar"; R.sub.textContent = e.message; return; }
    // Zufallswert dieses Tabs: Bricht beim Öffnen die Verbindung ab, darf nur er noch einmal abholen (10 Minuten).
    const claimKey = "kuvert-claim-" + id;
    let claim = tab.get(claimKey);
    const resume = st.state === "read" && !!claim;
    if (st.state !== "waiting" && !resume) { cardGone(st, false); return; }

    cardHide();
    R.title.textContent = resume ? "Beim Öffnen unterbrochen" : "Jemand hat dir ein Kuvert geschickt";
    R.once.style.display = resume ? "none" : "";
    R.sub.textContent = resume ? "Die Verbindung ist abgebrochen, bevor die Nachricht angezeigt wurde. Öffne sie einfach noch einmal, das geht bis etwa 10 Minuten nach dem ersten Versuch."
      : st.hasPassword
      ? "Gib das Passwort ein. Nach dem Öffnen wird die Nachricht vom Server gelöscht."
      : "Nach dem Öffnen wird die Nachricht vom Server gelöscht. Öffne sie erst, wenn du sie in Ruhe lesen oder kopieren kannst.";
    if (!resume) R.meta.textContent = "Verfällt ungelesen am " + fmt(st.expiresAt);
    if (st.hasPassword) { R.passBlock.style.display = ""; setTimeout(() => R.pass.focus(), 200); }
    else R.openBlock.style.display = "";

    let busy = false;
    const go = async () => {
      if (busy) return;
      if (st.hasPassword && !R.pass.value) { note(R.note, "Bitte das Passwort eingeben.", "err"); R.pass.focus(); return; }
      busy = true;
      const btn = st.hasPassword ? R.open : R.openNoPass, label = btn.textContent;
      btn.disabled = true; btn.textContent = "Öffne…"; note(R.note, "", "");
      try {
        if (!claim) { claim = C.newToken(); tab.set(claimKey, claim); }
        const tries = st.hasPassword ? C.passVariants(R.pass.value) : [""];
        let k, res;
        for (let i = 0; !res; i++) {
          k = await C.unlock(key, tries[i]);
          try { res = await api("read", { id, token: k.token, claim }); }
          catch (e) {
            if (e.code === "network") e.message = "Die Verbindung ist abgebrochen. Tipp gleich noch einmal auf „" + label + "“, die Nachricht ist nicht verloren.";
            if (e.code !== "wrong_password" || i + 1 >= tries.length) throw e;
          }
        }
        let text;
        try { text = await C.open(res.ciphertext, k.encKey); }
        catch (e) { throw Object.assign(new Error("Die Nachricht konnte nicht entschlüsselt werden. Der Link ist beschädigt."), { status: -1 }); }
        try { history.replaceState(null, "", location.pathname); } catch (e) {}  // Schlüssel aus der Adresszeile entfernen
        cardHide();
        R.wax.classList.add("open");
        R.title.textContent = "Geöffnet";
        R.sub.textContent = "Kopiere sie jetzt, wenn du sie brauchst. Nach dem Schließen dieser Seite ist sie weg.";
        confirmRead(id, claim).then((ok) => {
          if (ok) tab.del(claimKey);
          R.sub.textContent = (ok ? "Die Nachricht ist vom Server gelöscht. " : "Der Server löscht die Nachricht in Kürze von selbst. ") + R.sub.textContent;
        });
        R.revealWrap.style.display = ""; R.reveal.textContent = text;
        R.after.style.display = "flex";
        R.copy.onclick = async () => { if (await copy(text)) toast("Inhalt kopiert"); };
      } catch (e) {
        if (e.status === 410) { cardGone((e.data && e.data.status) || { state: "unknown" }, false); if (e.code === "destroyed") note(R.note, e.message, "err"); }
        else { note(R.note, e.message, "err"); if (e.code === "wrong_password") { R.pass.value = ""; R.pass.focus(); } }
      } finally { busy = false; btn.disabled = false; btn.textContent = label; }
    };
    R.open.addEventListener("click", go);
    R.pass.addEventListener("keydown", (e) => { if (e.key === "Enter") go(); });
    R.openNoPass.addEventListener("click", go);
  }

  async function initStatus(id, token) {
    document.body.classList.add("statusmode");
    R.eyebrow.textContent = "Status deines Kuverts";
    R.foot.textContent = "Dieser Status-Link zeigt nur den Zustand. Den Inhalt kann er nicht öffnen.";
    let revokeBound = false;
    const load = async () => {
      let st;
      try { st = await api("status", { id, statusToken: token }); }
      catch (e) { R.title.textContent = e.status === 403 ? "Ungültiger Status-Link" : "Server nicht erreichbar"; R.sub.textContent = e.message; return; }
      if (!P.sent.load().some((x) => x.id === id) && st.state !== "unknown") {
        P.sent.upsert({ id, st: token, c: st.createdAt, e: st.expiresAt, r: st.readAt, n: !!st.notify, s: st.state });
      } else { const r = P.sent.apply(id, st); if (r.changed) P.announce(r.item); }
      if (st.state === "waiting") {
        cardHide();
        R.wax.classList.remove("gone", "open");
        R.title.textContent = "Wartet auf Öffnen";
        R.sub.textContent = "Dein Kuvert liegt verschlüsselt bereit. Diese Seite aktualisiert sich von selbst.";
        R.meta.textContent = "Erstellt " + fmt(st.createdAt) + " · verfällt " + fmt(st.expiresAt)
          + (st.failedAttempts ? " · " + st.failedAttempts + " falsche(s) Passwort(e)" : "")
          + (st.notify ? " · E-Mail-Meldung aktiv" : "");
        R.openBlock.style.display = ""; R.openNoPass.textContent = "Kuvert zurückziehen";
        R.openNoPass.classList.remove("btn-primary");
        if (!revokeBound) {
          revokeBound = true;
          R.openNoPass.addEventListener("click", async () => {
            if (!confirm("Dieses Kuvert zurückziehen? Der Link funktioniert danach nicht mehr.")) return;
            try { await api("revoke", { id, statusToken: token }); load(); } catch (e) { note(R.note, e.message, "err"); }
          });
        }
        return true;
      }
      cardGone(st, true);
      if (st.state !== "unknown") R.meta.textContent = "Erstellt " + fmt(st.createdAt);
      return false;
    };
    const again = await load();
    if (again) {
      const timer = setInterval(async () => { if (document.visibilityState === "visible" && !(await load())) clearInterval(timer); }, 15000);
    }
  }


  /* ---------------- Start ---------------- */
  const frag = C.parseFragment(location.hash);
  if (frag && frag.kind === "recipient") initRecipient(frag.id, frag.secret);
  else if (frag && frag.kind === "status") initStatus(frag.id, frag.secret);
  else initMarketing();
})();
