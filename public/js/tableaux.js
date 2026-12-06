/*
 * e-Arrêt — tableaux du back-office.
 * Chaque tableau de liste reçoit une zone de recherche :
 *  - tableau régulier (en-tête, une cellule par colonne) : DataTables (recherche, tri, pagination au-delà de 25 lignes) ;
 *  - tableau irrégulier (cellules fusionnées, champs de saisie) : filtre simple des lignes, sans DataTables.
 * Options par attribut sur la balise <table> :
 *  - data-eb-tableau="non"     : tableau laissé tel quel ;
 *  - data-eb-export            : boutons Copier, Excel, CSV, Imprimer (et PDF si la valeur contient « pdf ») ;
 *  - data-eb-pagination="N"    : lignes par page (25 par défaut).
 * Les erreurs de DataTables ne s'affichent plus en alerte : le tableau repasse au filtre simple.
 */
(function () {
    'use strict';
    var DT = window.DataTable;
    var LIGNES_PAR_PAGE = 25;

    var francais = {
        emptyTable: 'Aucune donnée',
        info: '_START_ à _END_ sur _TOTAL_ lignes',
        infoEmpty: 'Aucune ligne',
        infoFiltered: '(filtrées sur _MAX_)',
        lengthMenu: '_MENU_ lignes par page',
        loadingRecords: 'Chargement…',
        processing: 'Traitement…',
        search: 'Rechercher :',
        searchPlaceholder: 'Rechercher dans le tableau',
        zeroRecords: 'Aucune ligne ne correspond à la recherche',
        paginate: { first: 'Première', last: 'Dernière', next: 'Suivante', previous: 'Précédente' },
        aria: { orderable: 'Trier la colonne', orderableReverse: 'Trier en ordre inverse' },
        buttons: { copy: 'Copier', print: 'Imprimer', copyTitle: 'Copié', copySuccess: { 1: '1 ligne copiée', _: '%d lignes copiées' } }
    };

    var sansAccent = function (texte) {
        return (texte || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().replace(/\s+/g, ' ').trim();
    };

    // Ligne « aucune donnée » : une seule cellule fusionnée sur toute la largeur.
    var ligneVide = function (tbody) {
        var lignes = tbody.rows;
        return lignes.length === 1 && lignes[0].cells.length === 1 && (lignes[0].cells[0].colSpan || 1) > 1 ? lignes[0] : null;
    };

    var nbColonnes = function (table) {
        var entete = table.tHead && table.tHead.rows.length ? table.tHead.rows[table.tHead.rows.length - 1] : null;
        if (!entete) { return 0; }
        var n = 0;
        Array.prototype.forEach.call(entete.cells, function (c) { n += c.colSpan || 1; });
        return n;
    };

    var estReguliere = function (table) {
        var n = nbColonnes(table);
        if (n < 2 || table.tHead.rows.length !== 1 || table.tBodies.length !== 1) { return false; }
        if (Array.prototype.some.call(table.tHead.rows[0].cells, function (c) { return (c.colSpan || 1) > 1 || (c.rowSpan || 1) > 1; })) { return false; }
        if (table.querySelector('tbody input:not([type=hidden]), tbody select, tbody textarea, tbody table')) { return false; }
        var vide = ligneVide(table.tBodies[0]);
        return Array.prototype.every.call(table.tBodies[0].rows, function (ligne) {
            if (ligne === vide) { return true; }
            if (ligne.cells.length !== n) { return false; }
            return !Array.prototype.some.call(ligne.cells, function (c) { return (c.colSpan || 1) > 1 || (c.rowSpan || 1) > 1; });
        });
    };

    // Filtre simple : un champ au-dessus du tableau masque les lignes qui ne contiennent pas le texte saisi.
    var filtreSimple = function (table) {
        if (table.dataset.ebFiltre === 'oui' || !table.tBodies.length) { return; }
        table.dataset.ebFiltre = 'oui';
        var bloc = document.createElement('div');
        bloc.className = 'eb-filtre';
        var id = 'eb-filtre-' + Math.random().toString(36).slice(2, 8);
        bloc.innerHTML = '<label class="visually-hidden" for="' + id + '">Rechercher dans le tableau</label>' +
            '<input type="search" class="form-control form-control-sm" id="' + id + '" placeholder="Rechercher dans le tableau" autocomplete="off">' +
            '<span class="eb-filtre__compte" aria-live="polite"></span>';
        var conteneur = table.closest('.table-responsive, .eb-defile') || table;
        conteneur.parentNode.insertBefore(bloc, conteneur);
        var champ = bloc.querySelector('input');
        var compte = bloc.querySelector('.eb-filtre__compte');
        champ.addEventListener('input', function () {
            var terme = sansAccent(champ.value);
            var visibles = 0, total = 0;
            Array.prototype.forEach.call(table.tBodies, function (tbody) {
                Array.prototype.forEach.call(tbody.rows, function (ligne) {
                    total++;
                    var garde = terme === '' || sansAccent(ligne.textContent).indexOf(terme) !== -1;
                    ligne.hidden = !garde;
                    if (garde) { visibles++; }
                });
            });
            compte.textContent = terme === '' ? '' : visibles + ' / ' + total + ' lignes';
        });
    };

    var libelleSansTri = function (cellule) {
        var libelle = sansAccent(cellule.textContent);
        return libelle === '' || libelle === 'action' || libelle === 'actions' || libelle === '#';
    };

    // Tableau plus large que la carte : il défile dans son propre cadre au lieu de déborder de la page,
    // et la colonne des actions reste visible à droite.
    var defilement = function (table) {
        if (!table.closest('.table-responsive, .eb-defile')) {
            var parent = table.parentNode;
            if (DT && DT.isDataTable(table)) {
                parent.classList.add('eb-defile');
            } else {
                var cadre = document.createElement('div');
                cadre.className = 'eb-defile';
                parent.insertBefore(cadre, table);
                cadre.appendChild(table);
            }
        }
        // Valeurs d'un seul mot (références, dates, montants) : jamais coupées au tiret.
        Array.prototype.forEach.call(table.tBodies, function (tbody) {
            Array.prototype.forEach.call(tbody.rows, function (ligne) {
                Array.prototype.forEach.call(ligne.cells, function (c) {
                    var texte = c.textContent.trim();
                    if (texte.length > 0 && texte.length <= 30 && !/\s/.test(texte)) { c.classList.add('eb-mot'); }
                });
            });
        });
        var entete = table.tHead.rows[table.tHead.rows.length - 1];
        var derniere = entete.cells[entete.cells.length - 1];
        if (entete.cells.length < 3 || !libelleSansTri(derniere)) { return; }
        var n = nbColonnes(table);
        derniere.classList.add('eb-col-actions');
        Array.prototype.forEach.call(table.tBodies, function (tbody) {
            Array.prototype.forEach.call(tbody.rows, function (ligne) {
                var c = ligne.cells[ligne.cells.length - 1];
                if (c && ligne.cells.length === n && (c.colSpan || 1) === 1) { c.classList.add('eb-col-actions'); }
            });
        });
    };

    var chargerPdf = (function () {
        var promesse = null;
        return function (base) {
            if (window.pdfMake) { return Promise.resolve(); }
            if (!promesse) {
                var charger = function (src) {
                    return new Promise(function (ok, ko) {
                        var s = document.createElement('script'); s.src = src; s.onload = ok; s.onerror = ko; document.head.appendChild(s);
                    });
                };
                promesse = charger(base + 'pdfmake.min.js').then(function () { return charger(base + 'vfs_fonts.js'); });
            }
            return promesse;
        };
    })();

    var equiper = function (table) {
        if (table.dataset.ebTableau === 'non' || table.closest('[data-eb-tableau="non"]')) { return; }
        if (!table.tHead || !table.tHead.rows.length || !table.tBodies.length) { return; } // tableau de présentation (fiche) : rien à chercher
        if (table.parentNode.closest('table')) { return; }
        if (DT && DT.isDataTable(table)) { defilement(table); return; } // initialisé par sa page : seulement le défilement

        if (!DT || !estReguliere(table)) { defilement(table); filtreSimple(table); return; }

        var vide = ligneVide(table.tBodies[0]);
        var langue = Object.assign({}, francais);
        if (vide) { langue.emptyTable = vide.textContent.trim() || francais.emptyTable; vide.remove(); }

        var lignes = table.tBodies[0].rows.length;
        var parPage = parseInt(table.dataset.ebPagination || LIGNES_PAR_PAGE, 10);
        var entetes = table.tHead.rows[0].cells;
        var sansTri = [];
        Array.prototype.forEach.call(entetes, function (c, i) {
            if (libelleSansTri(c)) { sansTri.push(i); }
        });

        var options = {
            language: langue,
            order: [],                 // l'ordre du serveur est conservé tant qu'on ne trie pas
            paging: lignes > parPage,
            pageLength: parPage,
            lengthChange: lignes > parPage,
            info: lignes > parPage,
            autoWidth: false,
            columnDefs: sansTri.length ? [{ targets: sansTri, orderable: false, searchable: false }] : [],
            layout: { topStart: null, topEnd: 'search', bottomStart: 'info', bottomEnd: 'paging' }
        };

        if (table.hasAttribute('data-eb-export')) {
            var formats = ['copy', 'excel', 'csv', 'print'];
            var exporterPdf = /pdf/.test(table.getAttribute('data-eb-export') || '');
            var colonnes = function (idx) { return sansTri.indexOf(idx) === -1; };
            var boutons = formats.map(function (f) { return { extend: f, className: 'btn btn-light btn-sm', exportOptions: { columns: colonnes } }; });
            if (exporterPdf && window.pdfMake) { boutons.push({ extend: 'pdf', className: 'btn btn-light btn-sm', exportOptions: { columns: colonnes } }); }
            options.layout.topStart = { buttons: boutons };
        }

        try {
            new DT(table, options);
            defilement(table);
        } catch (erreur) {
            if (window.console) { console.warn('Tableau non équipé par DataTables', erreur); }
            table.dataset.ebErreur = String(erreur && erreur.message || erreur);
            filtreSimple(table);
        }
    };

    // Menus d'actions (…) dans un tableau qui défile : positionnés par rapport à la fenêtre,
    // sinon le cadre de défilement les coupe.
    if (window.bootstrap && window.bootstrap.Dropdown && window.bootstrap.Dropdown.Default) {
        window.bootstrap.Dropdown.Default.popperConfig = function () { return { strategy: 'fixed' }; };
    }

    if (DT) {
        DT.ext.errMode = function (reglages, code, message) {
            if (window.console) { console.warn('DataTables :', message); }
            var t = reglages && reglages.nTable;
            if (t) { t.dataset.ebErreur = message; }
        };
        // Français aussi pour les tableaux initialisés à la main.
        Object.assign(DT.defaults, { language: francais });
    }

    var tout = function () {
        var zone = document.getElementById('eb-contenu') || document.body;
        var tables = zone.querySelectorAll('table');
        var lancer = function () { Array.prototype.forEach.call(tables, equiper); };
        // La bibliothèque PDF (2 Mo) n'est chargée que si un tableau de la page propose l'export PDF.
        var pdf = Array.prototype.some.call(tables, function (t) { return /pdf/.test(t.getAttribute('data-eb-export') || ''); });
        if (!pdf || window.pdfMake) { lancer(); return; }
        var script = document.querySelector('script[src*="tableaux.js"]');
        var base = script ? script.src.replace(/js\/tableaux\.js.*$/, 'vendor/datatables/') : '/vendor/datatables/';
        chargerPdf(base).then(lancer, lancer);
    };
    // Après les scripts des pages (y compris les $(document).ready de jQuery, exécutés en différé) : un tableau
    // déjà initialisé par sa page est laissé tel quel.
    var differer = function () { window.setTimeout(tout, 0); };
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', differer); } else { differer(); }
    window.ebTableaux = { equiper: equiper, tout: tout };
})();
