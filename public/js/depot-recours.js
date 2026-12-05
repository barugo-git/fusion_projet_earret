/*
 * Assistant de dépôt d'un recours (site public) : comportements communs aux trois étapes.
 * Sans dépendance : remplace les copies jQuery de chaque étape.
 *
 * - select.linked-select[data-target][data-source] : listes liées département → commune → arrondissement ;
 * - [data-ajout-collection="#id"] : ajoute une entrée à la collection Symfony #id (attribut data-prototype) ;
 * - [data-action="delete"][data-target="#bloc"] : retire une entrée ;
 * - select[data-type-partie] : affiche les champs .physique ou .morale de son formulaire.
 */
(function () {
    'use strict';

    // Listes liées : les options viennent de /ajax/localite/... (JSON [{value, label}]).
    document.querySelectorAll('select.linked-select').forEach(function (source) {
        var cible = document.querySelector(source.dataset.target);
        if (!cible) { return; }
        var premiere = cible.options[0] ? cible.options[0].cloneNode(true) : null;
        var cache = {};
        source.addEventListener('change', function () {
            var id = source.value;
            cible.innerHTML = '';
            if (premiere) { cible.appendChild(premiere.cloneNode(true)); }
            cible.dispatchEvent(new Event('change', { bubbles: true }));
            if (!id || id === '0') { return; }
            var remplir = function (liste) {
                liste.forEach(function (item) {
                    var option = document.createElement('option');
                    option.value = item.value;
                    option.textContent = item.label;
                    cible.appendChild(option);
                });
            };
            if (cache[id]) { remplir(cache[id]); return; }
            cible.setAttribute('aria-busy', 'true');
            fetch(source.dataset.source.replace('id', encodeURIComponent(id)), { headers: { 'Accept': 'application/json' } })
                .then(function (r) { if (!r.ok) { throw new Error(r.status); } return r.json(); })
                .then(function (liste) { cache[id] = liste; remplir(liste); })
                .catch(function () { alert('Impossible de charger la liste. Réessayez dans un instant.'); })
                .finally(function () { cible.removeAttribute('aria-busy'); });
        });
    });

    // Collections (avocats, pièces) : ajout depuis le prototype, retrait par bouton.
    var compteurs = {};
    document.addEventListener('click', function (e) {
        var ajout = e.target.closest('[data-ajout-collection]');
        if (ajout) {
            var conteneur = document.querySelector(ajout.dataset.ajoutCollection);
            if (!conteneur || !conteneur.dataset.prototype) { return; }
            var cle = ajout.dataset.ajoutCollection;
            if (compteurs[cle] === undefined) {
                compteurs[cle] = conteneur.children.length + 100; // indices libres même après des retraits
            }
            var gabarit = document.createElement('template');
            gabarit.innerHTML = conteneur.dataset.prototype.replace(/__name__/g, String(compteurs[cle]++)).trim();
            var bloc = gabarit.content.firstElementChild;
            conteneur.appendChild(gabarit.content);
            var champ = bloc && bloc.querySelector('input, select, textarea');
            if (champ) { champ.focus(); }
            return;
        }
        var retrait = e.target.closest('[data-action="delete"][data-target]');
        if (retrait) {
            var cibleRetrait = document.querySelector(retrait.dataset.target);
            if (cibleRetrait) { cibleRetrait.remove(); }
        }
    });

    // Personne physique ou morale : seuls les champs utiles restent visibles.
    document.querySelectorAll('select[data-type-partie]').forEach(function (select) {
        var formulaire = select.form || document;
        var appliquer = function () {
            var type = select.value;
            formulaire.querySelectorAll('.physique').forEach(function (el) { el.hidden = type !== 'physique'; });
            formulaire.querySelectorAll('.morale').forEach(function (el) { el.hidden = type !== 'moral'; });
        };
        select.addEventListener('change', appliquer);
        appliquer();
    });
})();
