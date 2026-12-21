  </main><!-- end .page-content -->
</div><!-- end .main-wrap -->

<script>
// ===== USER MENU =====
function toggleUserMenu(e) {
  e.stopPropagation();
  const dd     = document.getElementById('user-menu-dd');
  const caret  = document.getElementById('user-chip-caret');
  const open   = dd.style.display !== 'none';
  dd.style.display    = open ? 'none' : 'block';
  caret.style.transform = open ? '' : 'rotate(180deg)';
}
document.addEventListener('click', function(e) {
  const wrap = document.getElementById('user-menu-wrap');
  if (wrap && !wrap.contains(e.target)) {
    const dd    = document.getElementById('user-menu-dd');
    const caret = document.getElementById('user-chip-caret');
    if (dd)    dd.style.display     = 'none';
    if (caret) caret.style.transform = '';
  }
});

// ===== NOTIFICATIONS =====
function toggleNotifs() {
  document.getElementById('notif-dropdown').classList.toggle('open');
}
document.addEventListener('click', e => {
  const dd = document.getElementById('notif-dropdown');
  if (!e.target.closest('.notif-btn') && !e.target.closest('.notif-dropdown')) {
    dd.classList.remove('open');
  }
});
function readNotif(id, lien) {
  fetch('<?= APP_URL ?>/api/notifications.php', {
    method: 'POST',
    headers: {'X-Requested-With':'XMLHttpRequest','Content-Type':'application/x-www-form-urlencoded'},
    body: 'action=mark_read&id=' + id
  }).then(() => { if (lien) window.location.href = '<?= APP_URL ?>' + lien; else refreshNotifs(); });
}
function markAllRead() {
  fetch('<?= APP_URL ?>/api/notifications.php', {
    method: 'POST',
    headers: {'X-Requested-With':'XMLHttpRequest','Content-Type':'application/x-www-form-urlencoded'},
    body: 'action=mark_all'
  }).then(() => refreshNotifs());
}
// ── Session expirée : l'onglet reste affiché avec sa saisie, mais toute requête
//    ramène désormais la page de connexion. Sans avertissement, on ne le
//    découvrait qu'au clic sur « Enregistrer », devant un message illisible.
//    Se reconnecter dans un AUTRE onglet suffit (même cookie) : le formulaire
//    de celui-ci n'est pas perdu.
function sessionExpiree() {
  if (document.getElementById('bandeau-session')) return;
  const b = document.createElement('div');
  b.id = 'bandeau-session';
  b.setAttribute('role', 'alert');
  b.style.cssText = 'position:fixed;top:0;left:0;right:0;z-index:10000;padding:12px 20px;background:#FEF3C7;color:#8A5A00;border-bottom:2px solid #FBBF24;font-size:14px;font-weight:600;text-align:center';
  b.innerHTML = 'Votre session a expiré (inactivité). <a href="<?= APP_URL ?>/login.php" target="_blank" rel="noopener" style="color:#8A5A00;text-decoration:underline">Reconnectez-vous dans un nouvel onglet</a>, puis revenez ici : ce que vous avez saisi est conservé.';
  document.body.appendChild(b);
}
function sessionRetablie() {
  const b = document.getElementById('bandeau-session');
  if (b) b.remove();
}
function refreshNotifs() {
  fetch('<?= APP_URL ?>/api/notifications.php?action=get', {
    headers: {'X-Requested-With':'XMLHttpRequest'}
  }).then(r => {
    if (r.redirected && /\/login\.php/i.test(r.url)) { sessionExpiree(); return null; }
    sessionRetablie();
    return r.json();
  }).then(d=>{
    if (!d || !d.success) return;
    const count = d.data.count || 0;
    if (window._notifsVues !== undefined && count > window._notifsVues && window.actualiserZonesLive) window.actualiserZonesLive();
    window._notifsVues = count;
    const badge = document.querySelector('.notif-count');
    const btn   = document.querySelector('.notif-btn');
    if (badge) { badge.textContent = count > 9 ? '9+' : count; badge.style.display = count > 0 ? '' : 'none'; }
    else if (count > 0 && btn) {
      const s = document.createElement('span');
      s.className = 'notif-count'; s.textContent = count > 9 ? '9+' : count;
      btn.appendChild(s);
    }
    const list = document.querySelector('.notif-list');
    if (!list) return;
    if (count === 0) { list.innerHTML = '<div class="notif-empty"><i class="ph ph-check-circle" aria-hidden="true"></i> Aucune notification</div>'; return; }
    const esc = s => String(s||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
    list.innerHTML = d.data.data.map(n=>`
      <div class="notif-item" data-id="${n.id}" data-lien="${esc(n.lien||'')}">
        <div class="n-titre">${esc(n.titre)}</div>
        <div class="n-date">${esc(n.created_at)}</div>
      </div>`).join('');
    list.querySelectorAll('.notif-item').forEach(el=>{
      el.addEventListener('click',()=>readNotif(el.dataset.id, el.dataset.lien));
    });
  }).catch(()=>{});
}
// Rafraîchir toutes les 20 secondes — pause quand l'onglet n'est pas
// visible, même principe que liveRefresh() ci-dessous : pas la peine
// d'interroger le serveur pour un écran que personne ne regarde.
setInterval(() => { if (!document.hidden) refreshNotifs(); }, 20000);
// Retour sur l'onglet (téléphone, autre application, écran verrouillé) : on
// vérifie tout de suite que la session tient, sans attendre les 20 secondes.
document.addEventListener('visibilitychange', () => { if (!document.hidden) refreshNotifs(); });

// ===== RAFRAICHISSEMENT LIVE (polling léger) =====
// Remplace périodiquement le contenu d'un conteneur par un fragment HTML
// renvoyé par le serveur (même page, ?fragment=1) — pas de connexion
// persistante (l'hébergement actuel ne le permet pas), juste un appel
// espacé. S'interrompt quand l'onglet n'est pas visible ou qu'une modale
// est ouverte : on ne doit jamais remplacer l'écran sous les yeux de
// quelqu'un qui a une fenêtre ouverte ou un champ en cours de saisie.
// Usage : liveRefresh({ url, container: '#id', interval: 10000 }).
function liveRefresh(opts) {
  const container = typeof opts.container === 'string' ? document.querySelector(opts.container) : opts.container;
  if (!container) return;
  const interval = opts.interval || 10000;
  // Par défaut : pause si une modale est ouverte, OU si le focus est
  // actuellement sur un champ de saisie à l'intérieur du conteneur (ex.
  // suivi_achats.php a des <input> de N° DA/BC directement dans le
  // tableau, sans modale — remplacer le HTML sous un champ en cours de
  // frappe effacerait ce que la personne est en train de taper).
  const isBusy = opts.isBusy || (() => {
    if (document.querySelector('.ach-modal-bg.open, .modal-overlay.show')) return true;
    const active = document.activeElement;
    return !!active && container.contains(active) && ['INPUT', 'TEXTAREA', 'SELECT'].includes(active.tagName);
  });
  let inFlight = false;
  let timer = null;
  // Une fois la session perdue, le rafraîchissement ne peut plus rien
  // rapporter : on l'arrête et on le dit, plutôt que de laisser un écran
  // figé qui se présente comme vivant.
  function arreter(raison) {
    if (timer) { clearInterval(timer); timer = null; }
    if (raison && typeof toast === 'function') toast(raison, 'danger');
  }
  function tick() {
    if (document.hidden || isBusy() || inFlight) return;
    inFlight = true;
    fetch(opts.url, { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
      .then(r => {
        // fetch() suit les redirections sans le dire : session expirée,
        // require_auth() renvoie un 302 vers login.php et la réponse finale
        // est un 200 — r.ok est donc vrai. Sans ce test, le HTML complet de
        // la page de connexion (formulaire, styles et scripts) s'injectait
        // dans le tableau de l'écran.
        if (r.redirected) { arreter('Session expirée — rechargez la page pour continuer.'); return null; }
        return r.ok ? r.text() : Promise.reject();
      })
      .then(html => {
        if (html === null) return;
        container.innerHTML = html;
        if (opts.onUpdate) opts.onUpdate();
      })
      .catch(() => {})
      .finally(() => { inFlight = false; });
  }
  timer = setInterval(tick, interval);
}

// ===== LISTE LIMITÉE À N LIGNES AVEC DÉFILEMENT =====
// <table data-lignes-visibles="6"> : son conteneur (.table-wrap) montre les
// N premières lignes, la suite défile, l'en-tête reste visible. Avec
// data-remplir-ecran, il va jusqu'au bas de la fenêtre (N lignes au moins). La hauteur
// est mesurée (les lignes n'ont pas toutes la même hauteur). Le style
// d'origine du conteneur est gardé dans data-style-orig, pour que
// l'actualisation automatique ne prenne pas la hauteur posée ici pour un
// changement venu du serveur.
(function () {
  function ajuster(t) {
    if (!t.getClientRects().length) return;            // onglet masqué : mesuré plus tard
    const n    = parseInt(t.dataset.lignesVisibles, 10) || 6;
    const wrap = t.closest('.table-wrap') || t.parentElement;
    if (wrap.dataset.styleOrig === undefined) wrap.dataset.styleOrig = wrap.getAttribute('style') || '';
    const lignes = Array.from(t.tBodies).flatMap(tb => Array.from(tb.rows)).filter(r => r.getClientRects().length);
    let haut = '';
    if (lignes.length > n) {
      const tete = t.tHead ? t.tHead.getBoundingClientRect().height : 0;
      let h = Math.ceil(tete + lignes.slice(0, n).reduce((s, r) => s + r.getBoundingClientRect().height, 0) + 2);
      // data-remplir-ecran="24" : la liste descend jusqu'au bas de la fenêtre
      // (moins cette marge), N lignes restant le minimum des petits écrans ;
      // sinon un grand écran gardait N lignes et une moitié vide.
      if (t.dataset.remplirEcran !== undefined) {
        const marge = parseInt(t.dataset.remplirEcran, 10) || 24;
        const dispo = Math.floor(window.innerHeight - (wrap.getBoundingClientRect().top + window.scrollY) - marge);
        const tout  = Math.ceil(tete + lignes.reduce((s, r) => s + r.getBoundingClientRect().height, 0) + 2);
        h = tout <= Math.max(h, dispo) ? 0 : Math.max(h, dispo);
      }
      if (h) haut = h + 'px';
    }
    if (wrap.style.overflowY !== 'auto') wrap.style.overflowY = 'auto';
    if (wrap.style.maxHeight !== haut) wrap.style.maxHeight = haut;
  }
  window.ajusterLignesVisibles = function (racine) {
    const r = racine || document;
    if (r.matches && r.matches('table[data-lignes-visibles]')) ajuster(r);
    r.querySelectorAll('table[data-lignes-visibles]').forEach(ajuster);
  };
  let prevu = null;
  const planifier = () => { clearTimeout(prevu); prevu = setTimeout(() => window.ajusterLignesVisibles(), 0); };
  document.addEventListener('DOMContentLoaded', planifier);
  window.addEventListener('load', planifier);
  window.addEventListener('resize', planifier);
  // Filtres, onglets, rechargements AJAX : la liste change, on remesure.
  new MutationObserver(muts => {
    // Lignes ajoutées ou filtrées, onglet affiché ; jamais le conteneur
    // lui-même, dont ajuster() modifie le style.
    if (muts.some(m => m.type === 'childList' || m.target.tagName === 'TR' ||
        (!m.target.classList.contains('table-wrap') && m.target.querySelector('table[data-lignes-visibles]'))))
      planifier();
  }).observe(document.body, { childList: true, subtree: true, attributes: true, attributeFilter: ['style', 'hidden', 'class'] });
})();

// ===== LISTES EN CARTES SUR TÉLÉPHONE (table.cartes-tel, cf. header.php) =====
// Recopie sur chaque cellule le libellé de sa colonne (data-label) et le rôle
// posé sur le <th> (data-carte). Relancé quand la liste change (filtres,
// actualisation automatique, pagination).
(function () {
  function etiqueter(t) {
    const ths = t.tHead ? Array.from(t.tHead.rows[0] ? t.tHead.rows[0].cells : []) : [];
    if (!ths.length) return;
    Array.from(t.tBodies).forEach(tb => Array.from(tb.rows).forEach(tr => {
      let col = 0;
      Array.from(tr.cells).forEach(td => {
        const th = ths[col];
        if (th && td.colSpan === 1) {
          const lib = th.textContent.replace(/\s+/g, ' ').trim();
          if (td.dataset.label !== lib) td.dataset.label = lib;
          const role = th.dataset.carte || '';
          if (role && td.dataset.carte !== role) td.dataset.carte = role;
        }
        col += td.colSpan || 1;
      });
    }));
  }
  // Mode automatique : tout tableau (page ou fenêtre) d'au moins 4 colonnes
  // passe en cartes sur téléphone. Exclus : data-tel="tableau" (tableau à garder tel
  // quel), en-tête sur plusieurs lignes, cellules fusionnées en hauteur,
  // tableau dans un tableau. Si la page n'a posé aucun rôle, ils sont déduits
  // des intitulés : 1re colonne nommée = titre, « Statut » ou « État » =
  // badge, « Action(s) » ou dernière colonne sans intitulé = boutons.
  // Tableau d'une page sans données : ses lignes arrivent peut-être plus tard
  // (AJAX), d'où la relance à chaque changement de la page.
  function auto(t) {
    if (t.classList.contains('cartes-tel') || t.dataset.tel) return;
    const vu = () => { t.dataset.tel = 'vu'; };
    if (!t.tHead || t.tHead.rows.length !== 1 || t.parentElement.closest('table') || t.querySelector('[rowspan]')) return vu();
    const ths = Array.from(t.tHead.rows[0].cells);
    const nb = ths.reduce((n, th) => n + (th.colSpan || 1), 0);
    if (nb < 2) return vu();
    // 2 ou 3 colonnes : en cartes seulement si le tableau, affiché sur un
    // téléphone, dépasse sa place (fenêtre de détail par exemple). Remesuré
    // à chaque changement : ses lignes peuvent arriver après coup.
    if (nb < 4 && (window.innerWidth > 768 || !t.offsetWidth || t.offsetWidth <= t.parentElement.clientWidth + 2)) return;
    if (!ths.some(th => th.dataset.carte)) {
      const txt = th => th.textContent.replace(/\s+/g, ' ').trim();
      const titre = ths.find(th => txt(th));
      if (titre) titre.dataset.carte = 'titre';
      const badge = ths.find(th => th !== titre && /^(statut|état)$/i.test(txt(th)));
      if (badge) badge.dataset.carte = 'badge';
      // Colonne de boutons seulement si ses cellules en contiennent : une
      // colonne « Actions » peut aussi être un nombre (journal d'activité).
      ths.forEach((th, i) => {
        if (th === titre || !(/^actions?$/i.test(txt(th)) || (i === ths.length - 1 && !txt(th)))) return;
        if (t.querySelector(':scope > tbody > tr > td:nth-child(' + (i + 1) + ') :is(button, a, form, select)')) th.dataset.carte = 'actions';
      });
    }
    t.classList.add('cartes-tel');
  }
  const tout = () => {
    document.querySelectorAll('table').forEach(auto);
    document.querySelectorAll('table.cartes-tel').forEach(etiqueter);
  };
  let prevu = null;
  const planifier = () => { clearTimeout(prevu); prevu = setTimeout(tout, 0); };
  document.addEventListener('DOMContentLoaded', tout);
  new MutationObserver(muts => { if (muts.some(m => m.type === 'childList')) planifier(); })
    .observe(document.documentElement, { childList: true, subtree: true });
})();

// ===== ACTUALISATION AUTOMATIQUE DES ZONES [data-live] =====
// Une page marque ses zones vivantes (indicateurs, liste) avec data-live et
// un id. Toutes les 30 s, et dès qu'une notification arrive ou qu'on revient
// sur l'onglet, la page est relue (même URL, filtres compris) et chaque zone
// qui a changé est remplacée : une nouvelle commande apparaît sans F5.
// Jamais sous les yeux de quelqu'un qui agit : pause si l'onglet est caché,
// si une fenêtre (modale) est ouverte, si un champ de la zone a le focus ou
// a été modifié (case cochée, saisie), ou si du texte y est sélectionné.
(function () {
  const INTERVALLE = 30000;
  const zones = () => Array.from(document.querySelectorAll('[data-live][id]'));
  if (!zones().length) return;

  function modaleOuverte() {
    return Array.from(document.querySelectorAll(
      '[id^="modal"], [id^="Modal"], .modal-overlay, .ach-modal-bg, .modal, dialog[open]'
    )).some(m => m.getClientRects().length > 0 && getComputedStyle(m).visibility !== 'hidden');
  }
  function zoneOccupee(z) {
    // Action en cours d'envoi dans la zone (bouton aria-busy) : on attend.
    if (z.querySelector('[aria-busy="true"]')) return true;
    const a = document.activeElement;
    if (a && z.contains(a) && (['INPUT', 'TEXTAREA', 'SELECT'].includes(a.tagName) || a.isContentEditable)) return true;
    const sel = window.getSelection && window.getSelection();
    if (sel && !sel.isCollapsed && sel.anchorNode && z.contains(sel.anchorNode)) return true;
    return Array.from(z.querySelectorAll('input, textarea, select')).some(c => {
      if (c.type === 'checkbox' || c.type === 'radio') return c.checked !== c.defaultChecked;
      if (c.tagName === 'SELECT') return Array.from(c.options).some(o => o.selected !== o.defaultSelected);
      return c.value !== c.defaultValue;
    });
  }
  // Comparaison sans ce que la pagination ajoute à l'affichage.
  function empreinte(el) {
    const c = el.cloneNode(true);
    c.querySelectorAll('.pg-nav').forEach(n => n.remove());
    // Une section dépliée par l'utilisateur n'est pas un changement de données.
    c.querySelectorAll('details').forEach(d => d.removeAttribute('open'));
    c.querySelectorAll('.pg-hors-page, .live-nouveau').forEach(n => {
      n.classList.remove('pg-hors-page', 'live-nouveau');
      if (!n.classList.length) n.removeAttribute('class');
    });
    c.querySelectorAll('[data-style-orig]').forEach(n => {
      if (n.dataset.styleOrig) n.setAttribute('style', n.dataset.styleOrig); else n.removeAttribute('style');
      n.removeAttribute('data-style-orig');
    });
    return c.outerHTML;
  }

  let enVol = false, arrete = false;
  function tick() {
    if (arrete || enVol || document.hidden || modaleOuverte()) return;
    const actives = zones().filter(z => !zoneOccupee(z));
    if (!actives.length) return;
    enVol = true;
    fetch(location.href, { credentials: 'same-origin', headers: { 'X-Live-Refresh': '1' } })
      .then(r => {
        if (r.redirected && /\/login\.php/i.test(r.url)) { arrete = true; return null; }
        return r.ok ? r.text() : null;
      })
      .then(html => {
        if (!html || document.hidden || modaleOuverte()) return;
        const doc = new DOMParser().parseFromString(html, 'text/html');
        actives.forEach(z => {
          if (!z.isConnected || zoneOccupee(z)) return;
          const neuf = doc.getElementById(z.id);
          if (!neuf || empreinte(neuf) === empreinte(z)) return;
          // La page de pagination affichée est conservée.
          const pages = Array.from(z.querySelectorAll('[data-paginer]')).map(t => t._pgPage || 1);
          z.querySelectorAll('[data-paginer]').forEach(t => { if (t._pgNav && !z.contains(t._pgNav)) t._pgNav.remove(); });
          // Position de défilement des listes et lignes déjà connues.
          const defil = Array.from(z.querySelectorAll('.table-wrap')).map(w => w.scrollTop);
          const cles  = new Set(Array.from(z.querySelectorAll('[data-cle]')).map(r => r.dataset.cle));
          // Sections dépliées (<details id>) : elles restent dépliées.
          const ouverts = new Set(Array.from(z.querySelectorAll('details[id][open]')).map(d => d.id));
          const importe = document.importNode(neuf, true);
          importe.querySelectorAll('[data-paginer]').forEach((t, i) => { if (pages[i] > 1) t._pgKeep = pages[i]; });
          z.replaceWith(importe);
          if (window.ajusterLignesVisibles) window.ajusterLignesVisibles(importe);
          importe.querySelectorAll('.table-wrap').forEach((w, i) => { if (defil[i]) w.scrollTop = defil[i]; });
          ouverts.forEach(id => { const d = importe.querySelector(`details[id="${CSS.escape(id)}"]`); if (d) d.open = true; });
          if (cles.size) importe.querySelectorAll('[data-cle]').forEach(r => { if (!cles.has(r.dataset.cle)) r.classList.add('live-nouveau'); });
        });
      })
      .catch(() => {})
      .finally(() => { enVol = false; });
  }
  window.actualiserZonesLive = tick;
  setInterval(tick, INTERVALLE);
  document.addEventListener('visibilitychange', () => { if (!document.hidden) tick(); });
})();

// ===== DÉCONNEXION AUTOMATIQUE APRÈS INACTIVITÉ =====
// Basé sur de vrais événements utilisateur (souris, clavier, tactile) —
// jamais sur les requêtes de fond (refreshNotifs, liveRefresh) : sinon un
// onglet resté ouvert et visible mais que personne ne touche ne se
// déconnecterait jamais, à cause du polling qui tournerait quand même.
(function() {
  // Même délai que le garde-fou serveur (session_delai_inactivite() :
  // 15 min, 8 h pour le livreur) : deux délais différents donneraient une
  // déconnexion qui dépend de l'onglet.
  const DELAI_MS = <?= (int)(function_exists('session_delai_inactivite') ? session_delai_inactivite() : INACTIVITY_TIMEOUT) * 1000 ?>;
  let timer = null;
  function reinitialiser() {
    if (timer) clearTimeout(timer);
    timer = setTimeout(() => {
      window.location.href = '<?= APP_URL ?>/logout.php?timeout=1';
    }, DELAI_MS);
  }
  ['mousemove', 'mousedown', 'keydown', 'scroll', 'touchstart'].forEach(evt => {
    document.addEventListener(evt, reinitialiser, { passive: true });
  });
  reinitialiser();
})();

// ===== SIDEBAR SCROLL RESTORE =====
(function() {
  const sidebar = document.querySelector('.sidebar');
  if (!sidebar) return;
  const KEY = 'digistock_sidebar_scroll';
  const saved = sessionStorage.getItem(KEY);
  if (saved) sidebar.scrollTop = parseInt(saved, 10);
  sidebar.addEventListener('scroll', () => {
    sessionStorage.setItem(KEY, sidebar.scrollTop);
  });
})();

// ===== TOAST NOTIFICATIONS =====
// Région aria-live unique et réutilisée (pas un <div> recréé à chaque appel) :
// un lecteur d'écran surveille un nœud stable de façon fiable, alors que
// détecter l'insertion répétée de nouveaux nœuds porteurs de role="status"
// est moins constant d'un lecteur d'écran à l'autre.
function toast(msg, type = 'success') {
  let t = document.getElementById('toast-live');
  const neuf = !t;
  if (neuf) {
    t = document.createElement('div');
    t.id = 'toast-live';
    t.setAttribute('role', 'status');
    t.setAttribute('aria-live', 'polite');
    t.setAttribute('aria-atomic', 'true');
    document.body.appendChild(t);
  }
  clearTimeout(t._hideTimer);
  t.className = `toast toast-${type}`;
  t.textContent = msg;   // texte, jamais du HTML : le message peut contenir une saisie
  setTimeout(() => t.classList.add('show'), neuf ? 10 : 0);
  t._hideTimer = setTimeout(() => t.classList.remove('show'), 3500);
}

// ── Lit une réponse fetch() en JSON, mais fait apparaître l'erreur réelle
//    (code HTTP + début du corps) si ce n'en est pas — sans elle, un fatal
//    PHP ou une coupure réseau fait échouer r.json() en silence : le bouton
//    « ne répond pas », sans aucun message ni dans l'écran ni ailleurs.
function achParseJson(r) {
  return r.text().then(t => {
    // Session perdue : require_auth() renvoie un 302 vers login.php, que fetch()
    // suit sans le dire — la « réponse » est la page de connexion, en HTTP 200.
    // Message clair plutôt que le début de ce HTML.
    if (r.redirected && /\/login\.php/i.test(r.url)) {
      if (typeof sessionExpiree === 'function') sessionExpiree();
      throw new Error('Votre session a expiré (inactivité). Reconnectez-vous dans un nouvel onglet : ce que vous avez saisi ici est conservé. Revenez ensuite sur cet onglet et recommencez.');
    }
    try {
      return JSON.parse(t);
    } catch (e) {
      // Avertissement ou notice PHP écrits avant la réponse : le serveur a
      // bien répondu (et exécuté l'action), seule la lecture échouait — et le
      // bouton restait muet. On récupère le JSON qui suit, et on signale la
      // sortie parasite dans la console pour qu'elle soit corrigée.
      const i = t.search(/\{\s*"success"\s*:/);
      const j = t.lastIndexOf('}');
      if (i > 0 && j > i) {
        try {
          const d = JSON.parse(t.slice(i, j + 1));
          console.warn('Sortie inattendue du serveur avant la réponse :', t.slice(0, i).trim());
          return d;
        } catch (e2) { /* illisible : erreur ci-dessous */ }
      }
      throw new Error(`Réponse serveur invalide (HTTP ${r.status}) : ${t.slice(0, 300)}`);
    }
  });
}
</script>

<style>
.toast {
  position: fixed; bottom: 24px; right: 24px; z-index: 9999;
  padding: 14px 20px; border-radius: 10px;
  font-size: 13.5px; font-weight: 500;
  box-shadow: 0 8px 24px rgba(0,0,0,.15);
  opacity: 0; transform: translateY(10px);
  transition: background-color .3s ease, border-color .3s ease, color .3s ease, box-shadow .3s ease, transform .3s ease, opacity .3s ease;
  max-width: 360px;
}
.toast.show { opacity: 1; transform: translateY(0); }
.toast-success { background: #eafaf1; color: #1e8449; border-left: 3px solid #27ae60; }
.toast-danger  { background: #fdf0ef; color: #922b21; border-left: 3px solid #e74c3c; }
.toast-warning { background: #fef9e7; color: #9a7d0a; border-left: 3px solid #f39c12; }
.toast-info    { background: #ebf5fb; color: #1a5276; border-left: 3px solid #2980b9; }

/* Pagination côté navigateur (voir script ci-dessous) */
.pg-hors-page { display: none !important; }
.pg-nav { display:flex; align-items:center; justify-content:space-between; gap:10px; flex-wrap:wrap;
          padding:12px 18px; border-top:1px solid var(--border); font-size:13px; color:var(--muted); }
.pg-nav .pg-btns { display:flex; gap:4px; align-items:center; flex-wrap:wrap; }
.pg-nav button { padding:6px 11px; border-radius:8px; border:1.5px solid var(--border); background:white;
                 color:var(--navy); font-size:13px; font-family:inherit; cursor:pointer; }
.pg-nav button.pg-actif { background:var(--navy); color:white; border-color:var(--navy); font-weight:700; }
.pg-nav button:disabled { opacity:.35; cursor:default; }
@media print { .pg-hors-page { display: revert !important; } .pg-nav { display:none !important; } }
</style>

<script>
// ===== PAGINATION CÔTÉ NAVIGATEUR =====
// Tout élément portant data-paginer="25" est découpé en pages de 25 :
//  - un <table> : ses lignes de <tbody> (sauf .total-row et [data-pg-fixe]) ;
//  - tout autre conteneur : ses enfants directs (cartes, blocs…).
// Les requêtes, indicateurs et exports de la page ne changent pas. Les lignes
// déjà masquées par un filtre de la page (style display:none) sont ignorées,
// et la pagination se recalcule quand un filtre ou un rechargement AJAX
// modifie le contenu (MutationObserver).
(function () {
  function elements(el) {
    if (el.tagName === 'TABLE') {
      return Array.from(el.tBodies).flatMap(tb => Array.from(tb.rows))
        .filter(r => !r.matches('.total-row,[data-pg-fixe]'));
    }
    return Array.from(el.children).filter(c => !c.matches('.pg-nav,[data-pg-fixe],script,style'));
  }
  function emplacementNav(el) {
    return el.closest('.table-wrap,.overflow-wrap,[data-pg-wrap]') || el;
  }
  function rendre(el) {
    const n   = parseInt(el.dataset.paginer, 10) || 25;
    const tous = elements(el);
    tous.forEach(r => r.classList.remove('pg-hors-page'));
    const vis = tous.filter(r => r.style.display !== 'none' && !r.hidden);
    // Retour en page 1 seulement si l'ensemble des lignes visibles a changé
    // (filtre, rechargement). Une saisie dans une ligne (couleur, état…)
    // modifie aussi des styles : elle ne doit pas faire changer de page.
    if (el._pgReset) {
      const avant = el._pgVis || [];
      if (el._pgKeep) { el._pgPage = el._pgKeep; el._pgKeep = 0; }
      else if (avant.length !== vis.length || vis.some((r, i) => r !== avant[i])) el._pgPage = 1;
      el._pgReset = false;
    }
    el._pgVis = vis;
    const pages = Math.ceil(vis.length / n);
    let nav = el._pgNav;
    if (pages <= 1) { if (nav) nav.style.display = 'none'; return; }
    el._pgPage = Math.min(Math.max(1, el._pgPage || 1), pages);
    const p = el._pgPage;
    vis.forEach((r, i) => { if (Math.floor(i / n) + 1 !== p) r.classList.add('pg-hors-page'); });
    if (!nav || !nav.isConnected) {
      nav = document.createElement('div');
      nav.className = 'pg-nav';
      emplacementNav(el).insertAdjacentElement('afterend', nav);
      nav.addEventListener('click', e => {
        const b = e.target.closest('button[data-pg]');
        if (!b || b.disabled) return;
        el._pgPage = +b.dataset.pg;
        rendre(el);
        const haut = emplacementNav(el).getBoundingClientRect().top;
        if (haut < 0) window.scrollBy({ top: haut - 80, behavior: 'smooth' });
      });
      el._pgNav = nav;
    }
    const btn = (lbl, pg, actif, off) =>
      `<button type="button" data-pg="${pg}" class="${actif ? 'pg-actif' : ''}" ${off ? 'disabled' : ''}>${lbl}</button>`;
    let h = btn('‹', p - 1, false, p <= 1);
    for (let i = 1; i <= pages; i++) {
      if (i === 1 || i === pages || Math.abs(i - p) <= 2) h += btn(i, i, i === p, false);
      else if (Math.abs(i - p) === 3) h += '<span style="padding:6px 4px">…</span>';
    }
    h += btn('›', p + 1, false, p >= pages);
    const de = (p - 1) * n + 1, a = Math.min(p * n, vis.length);
    nav.innerHTML = `<span>${de}–${a} sur ${vis.length.toLocaleString('fr-FR')} résultat${vis.length > 1 ? 's' : ''}</span><div class="pg-btns">${h}</div>`;
    nav.style.display = 'flex';
  }

  const enAttente = new Set();
  function planifier(el, retourPage1) {
    if (retourPage1) el._pgReset = true;
    if (enAttente.has(el)) return;
    enAttente.add(el);
    requestAnimationFrame(() => { enAttente.delete(el); rendre(el); });
  }
  window.paginerTableaux = function (racine) {
    (racine || document).querySelectorAll('[data-paginer]').forEach(el => planifier(el, false));
  };
  document.addEventListener('DOMContentLoaded', () => window.paginerTableaux());

  // Filtres (style des lignes) et rechargements AJAX (lignes remplacées) :
  // on recalcule et on revient à la page 1.
  new MutationObserver(muts => {
    for (const m of muts) {
      const t = m.target.nodeType === 1 ? m.target : m.target.parentElement;
      if (!t) continue;
      const el = t.closest('[data-paginer]');
      if (el) planifier(el, true);
      if (m.type === 'childList') m.addedNodes.forEach(nd => {
        if (nd.nodeType !== 1) return;
        if (nd.matches('[data-paginer]')) planifier(nd, true);
        nd.querySelectorAll && nd.querySelectorAll('[data-paginer]').forEach(x => planifier(x, true));
      });
    }
  }).observe(document.body, { childList: true, subtree: true, attributes: true, attributeFilter: ['style', 'hidden'] });
})();
</script>

</body>
</html>
