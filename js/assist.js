/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * Assistant d'appel — interface de la page assist.php.
 *
 * Principe
 * --------
 * 1. La page demande à Dolibarr (ajax/api.php?action=ticket) un ticket d'accès au flux de la téléphonie ;
 *    Dolibarr l'obtient du standard avec la clé de la société, que le navigateur ne voit jamais.
 * 2. Le navigateur ouvre le flux WebSocket du standard avec ce ticket et reçoit, pour les seuls appels de la
 *    société : début et fin d'appel, phrases transcrites, conseils et « pistes » extraites par l'IA
 *    (client entendu, intention, référence citée, projet, produits et quantités).
 * 3. À partir de ces pistes et du numéro de l'appelant, l'assistant PROPOSE : le client probable, les
 *    documents en cours, la création d'un projet, d'un devis, l'ajout des produits entendus.
 *    Rien n'est écrit dans Dolibarr sans un clic de l'utilisateur.
 *
 * Sécurité de l'affichage : tout texte venant de l'appel ou de la base est posé avec textContent,
 * jamais en HTML.
 *
 * État conservé par appel dans sessionStorage (client choisi, projet, devis, produits ajoutés) : recharger
 * la page en cours d'appel ne perd rien.
 */
// Dolibarr charge ce script dans <head>, avant le cadre #mmicallassist : on attend que la page soit construite.
(function (demarrer) {
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', demarrer);
	} else {
		demarrer();
	}
})(function () {
	'use strict';

	var racine = document.getElementById('mmicallassist');
	if (!racine) {
		return;
	}
	var CONF = JSON.parse(racine.getAttribute('data-config'));
	var T = CONF.textes;

	// Correspondance entre l'intention entendue et l'onglet de documents à ouvrir.
	var ONGLETS = [
		{type: 'devis', titre: T.Quotes},
		{type: 'commande', titre: T.Orders},
		{type: 'expedition', titre: T.Shipments},
		{type: 'facture', titre: T.Invoices}
	];
	var CLE_MANUELLE = 'manuel';

	// ------------------------------------------------------------------ état

	var appels = {};          // clé d'appel → {cle, numero, sens, debut, fini, phrases[], pistes, societe}
	var courant = null;       // clé de l'appel affiché
	var choixManuel = false;  // l'utilisateur a choisi un appel : on ne suit plus automatiquement le dernier
	var cache = {};           // réponses de l'API déjà obtenues (clé = action + paramètres)
	var ws = null, attente = 1000;

	/** État de travail d'un appel (client choisi, projet, devis…), conservé dans sessionStorage. */
	function travail(cle) {
		var k = 'mmicallassist:' + cle, v = null;
		try {
			v = JSON.parse(sessionStorage.getItem(k));
		} catch (e) { /* stockage indisponible : on travaille en mémoire */ }
		return v || vierge();
	}
	/** État de travail d'un appel qui commence : rien n'est encore choisi ni créé. */
	function vierge() {
		return {socid: 0, client: null, projet: null, devis: null, ajoutes: {}, form: {}, onglet: '', qtes: {}};
	}
	function enregistrer(cle, v) {
		try {
			sessionStorage.setItem('mmicallassist:' + cle, JSON.stringify(v));
		} catch (e) { /* idem */ }
	}

	// ------------------------------------------------------------------ outils DOM

	/** Crée un élément : el('div', {class: 'x'}, [enfants ou textes]). Les textes passent par textContent. */
	function el(tag, attrs, enfants) {
		var e = document.createElement(tag);
		Object.keys(attrs || {}).forEach(function (k) {
			if (k === 'onclick' || k === 'oninput' || k === 'onchange' || k === 'onkeydown') {
				e[k] = attrs[k];
			} else if (attrs[k] !== null && attrs[k] !== undefined && attrs[k] !== false) {
				e.setAttribute(k, attrs[k]);
			}
		});
		(enfants || []).forEach(function (c) {
			if (c === null || c === undefined || c === false) {
				return;
			}
			e.appendChild(typeof c === 'string' || typeof c === 'number' ? document.createTextNode(String(c)) : c);
		});
		return e;
	}
	function bouton(texte, action, classe) {
		return el('button', {type: 'button', class: classe || 'button smallpaddingimp', onclick: action}, [texte]);
	}
	function lien(texte, url) {
		return el('a', {href: url, target: '_blank', rel: 'noopener'}, [texte]);
	}
	function heure(t) {
		var d = new Date(t * 1000);
		return d.toLocaleTimeString('fr-FR', {hour: '2-digit', minute: '2-digit'});
	}

	// ------------------------------------------------------------------ API Dolibarr

	/**
	 * Appelle ajax/api.php. Les lectures sont mises en cache pour la durée de la page (une même phrase
	 * entendue deux fois ne relance pas la recherche) ; les écritures passent en POST avec le jeton CSRF.
	 */
	function api(action, params, ecriture) {
		params = params || {};
		var cle = action + '?' + JSON.stringify(params);
		if (!ecriture && cache[cle]) {
			return cache[cle];
		}
		var url = CONF.api + '?action=' + encodeURIComponent(action), opts = {credentials: 'same-origin'};
		if (ecriture) {
			var fd = new FormData();
			fd.append('token', CONF.token);
			Object.keys(params).forEach(function (k) { fd.append(k, params[k]); });
			opts.method = 'POST';
			opts.body = fd;
		} else {
			Object.keys(params).forEach(function (k) { url += '&' + k + '=' + encodeURIComponent(params[k]); });
		}
		var p = fetch(url, opts).then(function (r) {
			return r.json().catch(function () { return {ok: false, erreur: 'HTTP ' + r.status}; });
		}).then(function (j) {
			if (!j.ok) {
				throw new Error(j.erreur || 'Erreur');
			}
			return j.data;
		});
		if (!ecriture) {
			cache[cle] = p;
			p.catch(function () { delete cache[cle]; });   // une erreur ne reste pas en cache
		}
		return p;
	}

	/** Affiche une erreur avec le mécanisme de messages de Dolibarr (s'il est chargé). */
	function erreur(e) {
		var m = (e && e.message) ? e.message : String(e);
		if (window.$ && $.jnotify) {
			$.jnotify(m, 'error', true);
		} else {
			window.alert(m);
		}
	}

	// ------------------------------------------------------------------ flux de la téléphonie

	/** Obtient un ticket puis ouvre le flux ; se reconnecte seul, de plus en plus lentement (30 s au plus). */
	function connecter() {
		poserEtat('Connecting');
		api('ticket', {}, true).then(function (d) {
			ws = new WebSocket(d.ws + (d.ws.indexOf('?') < 0 ? '?' : '&') + 'ticket=' + encodeURIComponent(d.ticket));
			ws.onopen = function () {
				attente = 1000;
				poserEtat('Connected');
			};
			ws.onmessage = function (m) {
				try {
					recevoir(JSON.parse(m.data));
				} catch (e) {
					console.error('mmicallassist', e);
				}
			};
			ws.onclose = function () {
				poserEtat('Disconnected');
				reessayer();
			};
		}).catch(function (e) {
			// Module non configuré : inutile d'insister, l'assistant reste utilisable à la main.
			poserEtat(/configur/i.test(e.message) ? 'NotConfigured' : 'Disconnected', e.message);
			if (!/configur/i.test(e.message)) {
				reessayer();
			}
		});
	}
	function reessayer() {
		setTimeout(connecter, attente);
		attente = Math.min(attente * 2, 30000);
	}

	/**
	 * Un événement du standard. Types : debut, info, phrase, conseil, pistes, resume, fin.
	 * Chaque événement porte « appel », la clé de la conversation.
	 */
	function recevoir(ev) {
		if (!ev || typeof ev.appel !== 'string') {
			return;
		}
		var a = appels[ev.appel];
		if (!a) {
			a = appels[ev.appel] = {cle: ev.appel, numero: '', sens: 'entrant', debut: ev.t || Date.now() / 1000,
				fini: false, phrases: [], pistes: null, societe: '', resume: ''};
		}
		switch (ev.type) {
			case 'debut':
				a.numero = ev.numero || a.numero;
				a.sens = ev.sens || a.sens;
				a.debut = ev.t || a.debut;
				a.fini = false;
				break;
			case 'info':
				a.societe = ev.societe_nom || a.societe;
				break;
			case 'phrase':
				a.phrases.push({qui: ev.qui, texte: ev.texte, t: ev.t});
				break;
			case 'conseil':
				a.phrases.push({qui: 'conseil', texte: ev.texte, t: ev.t});
				break;
			case 'pistes':
				a.pistes = ev.pistes || null;
				break;
			case 'resume':
				a.resume = ev.texte || '';
				break;
			case 'fin':
				a.fini = true;
				break;
			default:
				return;
		}
		// Suivi automatique : sans choix de l'utilisateur, on affiche l'appel en cours le plus récent.
		if (!choixManuel && (!courant || appels[courant].fini || courant === CLE_MANUELLE) && !a.fini) {
			courant = a.cle;
		}
		if (!courant) {
			courant = a.cle;
		}
		rendreAppels();
		if (a.cle === courant) {
			rendreTout(ev.type);
		}
	}

	// ------------------------------------------------------------------ cadre de la page

	var zone = {};
	function construire() {
		zone.etat = el('span', {class: 'mmica-etat'});
		zone.appels = el('div', {class: 'mmica-appels'});
		var saisie = el('input', {type: 'tel', class: 'flat minwidth150', placeholder: T.ManualNumber,
			value: CONF.tel || ''});
		var chercher = function () {
			ouvrirManuel(saisie.value);
		};
		saisie.onkeydown = function (e) {
			if (e.key === 'Enter') {
				chercher();
			}
		};
		zone.barre = el('div', {class: 'mmica-barre'}, [zone.etat, zone.appels,
			el('span', {class: 'mmica-manuel'}, [saisie, bouton(T.Search, chercher)])]);

		zone.transcription = el('div', {class: 'mmica-fil'});
		zone.resume = el('div', {class: 'mmica-resume'});
		zone.client = el('div', {class: 'mmica-bloc'});
		zone.demande = el('div', {class: 'mmica-bloc'});
		zone.projet = el('div', {class: 'mmica-bloc'});
		zone.produits = el('div', {class: 'mmica-bloc'});

		racine.appendChild(zone.barre);
		racine.appendChild(el('div', {class: 'mmica-colonnes'}, [
			el('div', {class: 'mmica-gauche'}, [el('h3', {}, [T.Transcript]), zone.resume, zone.transcription]),
			el('div', {class: 'mmica-droite'}, [zone.client, zone.demande, zone.projet, zone.produits])
		]));

		// Un bloc en cours de saisie n'est pas redessiné (on perdrait le curseur) : il l'est en sortant.
		[zone.client, zone.demande, zone.projet, zone.produits].forEach(function (z) {
			z.addEventListener('focusout', function () {
				setTimeout(function () {
					if (z._sale && !z.contains(document.activeElement)) {
						z._sale = false;
						z._rendre();
					}
				}, 0);
			});
		});
	}

	/** Redessine un bloc, sauf si l'utilisateur y saisit quelque chose (il le sera à la sortie du champ). */
	function rendreBloc(z, fonction) {
		z._rendre = function () {
			while (z.firstChild) {
				z.removeChild(z.firstChild);
			}
			fonction(z);
		};
		if (z.contains(document.activeElement) && document.activeElement.tagName === 'INPUT') {
			z._sale = true;
			return;
		}
		z._rendre();
	}

	function poserEtat(etat, detail) {
		zone.etat.className = 'mmica-etat mmica-etat-' + etat.toLowerCase();
		zone.etat.textContent = T[etat] + (detail ? ' : ' + detail : '');
	}

	/** Onglets des appels connus : les appels en cours d'abord, puis les terminés (les 5 derniers). */
	function rendreAppels() {
		var liste = Object.keys(appels).map(function (k) { return appels[k]; });
		liste.sort(function (a, b) { return (a.fini - b.fini) || (b.debut - a.debut); });
		while (zone.appels.firstChild) {
			zone.appels.removeChild(zone.appels.firstChild);
		}
		if (!liste.length) {
			zone.appels.appendChild(el('span', {class: 'opacitymedium'}, [T.NoCall]));
		}
		liste.slice(0, 6).forEach(function (a) {
			var titre = (a.cle === CLE_MANUELLE ? '✎ ' : (a.sens === 'sortant' ? '↗ ' : '↘ '))
				+ (a.numero || T.HiddenNumber) + (a.fini ? ' · ' + T.CallEnded : ' · ' + heure(a.debut));
			zone.appels.appendChild(el('span', {
				class: 'mmica-appel' + (a.cle === courant ? ' actif' : '') + (a.fini ? ' fini' : ''),
				onclick: function () {
					choixManuel = true;
					courant = a.cle;
					rendreAppels();
					rendreTout();
				}
			}, [titre]));
		});
	}

	/** Sans téléphonie (ou pour un autre numéro) : on crée un « appel » manuel avec le numéro saisi. */
	function ouvrirManuel(numero) {
		numero = (numero || '').trim();
		appels[CLE_MANUELLE] = {cle: CLE_MANUELLE, numero: numero, sens: 'entrant', debut: Date.now() / 1000,
			fini: false, phrases: [], pistes: null, societe: '', resume: ''};
		var w = travail(CLE_MANUELLE);
		if (w.numero !== numero) {            // autre numéro : on repart de zéro
			w = vierge();
			w.numero = numero;
			enregistrer(CLE_MANUELLE, w);
		}
		choixManuel = true;
		courant = CLE_MANUELLE;
		rendreAppels();
		rendreTout();
	}

	/** Redessine ce qui dépend de l'événement reçu (tout, à défaut). */
	function rendreTout(type) {
		if (!courant || !appels[courant]) {
			return;
		}
		rendreTranscription();
		if (type === 'phrase' || type === 'conseil') {
			return;   // une phrase seule ne change pas les propositions : seules les pistes le font
		}
		rendreClient();
		rendreDemande();
		rendreProjet();
		rendreProduits();
	}

	// ------------------------------------------------------------------ transcription

	function rendreTranscription() {
		var a = appels[courant], bas = zone.transcription.scrollTop + zone.transcription.clientHeight
			>= zone.transcription.scrollHeight - 30;
		while (zone.transcription.firstChild) {
			zone.transcription.removeChild(zone.transcription.firstChild);
		}
		a.phrases.forEach(function (p) {
			// qui : client (l'appelant), vous (le conseiller), assistante (l'IA du standard, avant le transfert),
			// systeme (menus et événements du standard), conseil (conseil de l'IA pendant l'appel).
			var noms = {client: T.Caller, vous: T.Advisor, assistante: T.Assistant, systeme: T.System, conseil: T.AiAdvice};
			var qui = noms[p.qui] || p.qui;
			zone.transcription.appendChild(el('div', {class: 'mmica-phrase mmica-' + (p.qui || 'autre')}, [
				el('span', {class: 'mmica-qui'}, [qui + (p.t ? ' · ' + heure(p.t) : '')]),
				el('div', {}, [p.texte])
			]));
		});
		if (bas) {   // on ne fait défiler que si l'utilisateur lisait déjà la fin
			zone.transcription.scrollTop = zone.transcription.scrollHeight;
		}
		var r = (a.pistes && a.pistes.resume) || a.resume;
		zone.resume.textContent = r ? T.Summary + ' : ' + r : '';
		zone.resume.style.display = r ? '' : 'none';
	}

	// ------------------------------------------------------------------ bloc « Client »

	/** Nom entendu : la société si l'appelant en a donné une, sinon prénom et nom. */
	function nomEntendu(p) {
		var c = (p && p.client) || {};
		return (c.societe || [c.prenom, c.nom].filter(Boolean).join(' ') || '').trim();
	}

	function rendreClient() {
		var a = appels[courant], w = travail(courant);
		rendreBloc(zone.client, function (z) {
			z.appendChild(el('h3', {}, [T.Client]));

			// Client déjà validé : sa fiche résumée, et de quoi en changer.
			if (w.socid && w.client) {
				var c = w.client;
				z.appendChild(el('div', {class: 'mmica-choisi'}, [
					lien(c.nom, c.url), c.code_client ? ' (' + c.code_client + ')' : '',
					el('div', {class: 'opacitymedium'}, [[c.cp, c.ville].filter(Boolean).join(' '),
						c.contact ? ' · ' + T.Contact + ' : ' + c.contact : '']),
					bouton(T.Change, function () {
						w.socid = 0;
						w.client = null;
						enregistrer(courant, w);
						rendreTout();
					}, 'button buttongen smallpaddingimp')
				]));
				return;
			}

			// Candidats : par le numéro de l'appelant, puis par le nom entendu.
			var liste = el('div', {}, [el('span', {class: 'opacitymedium'}, ['…'])]);
			z.appendChild(liste);
			api('tiers', {tel: a.numero || '', nom: nomEntendu(a.pistes)}).then(function (tiers) {
				while (liste.firstChild) {
					liste.removeChild(liste.firstChild);
				}
				if (!tiers.length) {
					liste.appendChild(el('div', {class: 'opacitymedium'}, [T.NoCandidate]));
				}
				tiers.forEach(function (t) {
					liste.appendChild(el('div', {class: 'mmica-ligne'}, [
						el('span', {class: 'badge ' + (t.raison === 'tel' ? 'badge-status4' : 'badge-status1')},
							[t.raison === 'tel' ? T.ByPhone : T.ByName]), ' ',
						lien(t.nom, t.url), t.code_client ? ' (' + t.code_client + ')' : '',
						el('span', {class: 'opacitymedium'}, [' ' + [t.cp, t.ville].filter(Boolean).join(' ')
							+ (t.contact ? ' · ' + t.contact : '')]),
						' ', bouton(T.ThisIsTheClient, function () { choisirClient(t); }, 'button butActionSmall')
					]));
				});
			}).catch(function (e) {
				liste.textContent = e.message;
			});

			if (CONF.droits.creerTiers) {
				z.appendChild(formulaireClient(a, w));
			}
		});
	}

	function choisirClient(t) {
		var w = travail(courant);
		w.socid = t.id;
		w.client = t;
		enregistrer(courant, w);
		rendreTout();
	}

	/**
	 * Formulaire de création du tiers, prérempli avec ce que l'IA a entendu. Ce que l'utilisateur tape est
	 * gardé (w.form) et n'est jamais écrasé par une piste arrivée ensuite.
	 */
	function formulaireClient(a, w) {
		var c = (a.pistes && a.pistes.client) || {};
		var proposes = {nom: nomEntendu(a.pistes), tel: a.numero || c.telephone || '', email: c.email || '',
			cp: c.code_postal || '', ville: c.ville || ''};
		var champs = [['nom', T.Name], ['tel', T.Phone], ['email', T.Email], ['cp', T.Zip], ['ville', T.Town]];
		var form = el('div', {class: 'mmica-form'});
		champs.forEach(function (ch) {
			var k = ch[0];
			form.appendChild(el('label', {}, [ch[1], el('input', {
				type: 'text', class: 'flat', value: w.form[k] !== undefined ? w.form[k] : proposes[k],
				oninput: function (e) {
					w.form[k] = e.target.value;
					enregistrer(courant, w);
				}
			})]));
		});
		form.appendChild(bouton(T.CreateTheClient, function () {
			var d = {};
			champs.forEach(function (ch) {
				d[ch[0]] = w.form[ch[0]] !== undefined ? w.form[ch[0]] : proposes[ch[0]];
			});
			api('creer_tiers', d, true).then(choisirClient).catch(erreur);
		}, 'button butAction'));
		return el('details', {class: 'mmica-creer'}, [el('summary', {}, [T.CreateClient]), form]);
	}

	// ------------------------------------------------------------------ bloc « Demande » (documents)

	function rendreDemande() {
		var a = appels[courant], w = travail(courant), p = a.pistes || {};
		rendreBloc(zone.demande, function (z) {
			z.appendChild(el('h3', {}, [T.Request,
				p.intention ? el('span', {class: 'badge badge-status1 mmica-intention'}, [p.intention]) : null]));

			// Référence citée (« ma commande CO2412-0031 ») : recherche directe, tous clients visibles.
			if (p.reference) {
				var zr = el('div', {}, [el('div', {class: 'opacitymedium'}, [T.Reference + ' « ' + p.reference + ' »'])]);
				z.appendChild(zr);
				api('reference', {ref: p.reference}).then(function (docs) {
					zr.appendChild(tableDocuments(docs, w, true));
				}).catch(function (e) { zr.appendChild(el('div', {}, [e.message])); });
			}

			if (!w.socid) {
				z.appendChild(el('div', {class: 'opacitymedium'}, [T.ChooseClientFirst]));
				return;
			}

			// Onglet : celui choisi par l'utilisateur, sinon celui de l'intention entendue, sinon les devis.
			var actif = w.onglet || (ONGLETS.some(function (o) { return o.type === p.intention; }) ? p.intention : 'devis');
			var onglets = el('div', {class: 'mmica-onglets'});
			ONGLETS.forEach(function (o) {
				onglets.appendChild(el('span', {class: 'mmica-onglet' + (o.type === actif ? ' actif' : ''),
					onclick: function () {
						w.onglet = o.type;
						enregistrer(courant, w);
						rendreDemande();
					}}, [o.titre]));
			});
			z.appendChild(onglets);
			var zd = el('div', {}, ['…']);
			z.appendChild(zd);
			api('documents', {socid: w.socid, type: actif}).then(function (docs) {
				zd.textContent = '';
				zd.appendChild(tableDocuments(docs, w, false));
			}).catch(function (e) { zd.textContent = e.message; });
		});
	}

	/** Tableau de documents ; un devis brouillon du client peut devenir le devis de travail de l'appel. */
	function tableDocuments(docs, w, avecType) {
		if (!docs.length) {
			return el('div', {class: 'opacitymedium'}, [T.NoDocument]);
		}
		var t = el('table', {class: 'noborder centpercent'});
		docs.forEach(function (d) {
			// Un brouillon du client peut devenir le devis de travail (sauf s'il l'est déjà).
			var utiliser = d.type === 'devis' && d.brouillon && d.socid === w.socid && d.id !== w.devis && CONF.droits.creerDevis
				? bouton(T.UseThisQuote, function () {
					w.devis = d.id;
					enregistrer(courant, w);
					rendreProjet();
					rendreProduits();
				}, 'button butActionSmall') : null;
			t.appendChild(el('tr', {class: 'oddeven' + (d.en_cours ? ' mmica-encours' : '')}, [
				avecType ? el('td', {}, [d.type]) : null,
				el('td', {}, [lien(d.ref, d.url), d.ref_client ? el('div', {class: 'opacitymedium small'}, [d.ref_client]) : null]),
				el('td', {}, [d.date]),
				el('td', {class: 'right'}, [d.montant]),
				el('td', {}, [d.statut]),
				el('td', {}, [utiliser])
			]));
		});
		return t;
	}

	// ------------------------------------------------------------------ bloc « Projet et devis »

	function rendreProjet() {
		var a = appels[courant], w = travail(courant), p = a.pistes || {};
		rendreBloc(zone.projet, function (z) {
			z.appendChild(el('h3', {}, [T.ProjectAndQuote]));
			if (!w.socid) {
				z.appendChild(el('div', {class: 'opacitymedium'}, [T.ChooseClientFirst]));
				return;
			}

			// Projet : déjà créé pendant cet appel, ou proposé avec le titre entendu.
			if (w.projet) {
				z.appendChild(el('div', {}, [T.Project + ' : ', lien(w.projet.ref + ' — ' + w.projet.titre, w.projet.url)]));
			} else if (CONF.droits.creerProjet) {
				var titre = el('input', {type: 'text', class: 'flat minwidth300', placeholder: T.ProjectTitle,
					value: w.form.projet !== undefined ? w.form.projet : (p.projet || ''),
					oninput: function (e) {
						w.form.projet = e.target.value;
						enregistrer(courant, w);
					}});
				z.appendChild(el('div', {class: 'mmica-ligne'}, [titre, ' ', bouton(T.CreateProject, function () {
					api('creer_projet', {socid: w.socid, titre: titre.value, description: resumeAppel(a)}, true)
						.then(function (pr) {
							w.projet = pr;
							enregistrer(courant, w);
							rendreProjet();
						}).catch(erreur);
				}, 'button butActionSmall')]));
			}

			// Devis de travail : ses lignes, ou le bouton pour le créer.
			if (w.devis) {
				var zd = el('div', {}, ['…']);
				z.appendChild(zd);
				api('devis', {id: w.devis, v: w.version || 0}).then(function (d) {
					zd.textContent = '';
					zd.appendChild(afficherDevis(d));
				}).catch(function (e) { zd.textContent = e.message; });
			} else if (CONF.droits.creerDevis) {
				z.appendChild(bouton(T.CreateQuote, function () {
					creerDevis(a, w).catch(erreur);
				}, 'button butAction'));
			}
		});
	}

	/** Résumé de l'appel pour la description du projet ou la note du devis. */
	function resumeAppel(a) {
		var r = (a.pistes && a.pistes.resume) || a.resume || '';
		return (r ? r + '\n' : '') + T.Phone + ' : ' + (a.numero || T.HiddenNumber) + ' — ' + new Date(a.debut * 1000).toLocaleString('fr-FR');
	}

	function creerDevis(a, w) {
		return api('creer_devis', {socid: w.socid, projetid: w.projet ? w.projet.id : 0, note: resumeAppel(a)}, true)
			.then(function (d) {
				w.devis = d.id;
				w.version = (w.version || 0) + 1;
				enregistrer(courant, w);
				rendreProjet();
				rendreProduits();
				return d;
			});
	}

	function afficherDevis(d) {
		var t = el('table', {class: 'noborder centpercent'});
		d.lignes.forEach(function (l) {
			t.appendChild(el('tr', {class: 'oddeven'}, [el('td', {}, [l.ref]), el('td', {}, [l.libelle]),
				el('td', {class: 'right'}, [l.qte]), el('td', {class: 'right'}, [l.total_ht])]));
		});
		t.appendChild(el('tr', {class: 'liste_total'}, [el('td', {colspan: 3}, [T.Total]),
			el('td', {class: 'right'}, [d.total_ht + ' HT'])]));
		return el('div', {}, [
			el('div', {}, [T.Quote + ' : ', lien(d.ref, d.url), d.brouillon ? '' : ' — ' + T.NotDraft]), t]);
	}

	// ------------------------------------------------------------------ bloc « Produits entendus »

	function rendreProduits() {
		var a = appels[courant], w = travail(courant), p = a.pistes || {};
		rendreBloc(zone.produits, function (z) {
			z.appendChild(el('h3', {}, [T.ProductsHeard]));
			var entendus = (p.produits || []).filter(function (x) { return x && x.texte; });
			if (!entendus.length) {
				z.appendChild(el('div', {class: 'opacitymedium'}, [T.NoProductHeard]));
			}
			entendus.forEach(function (x) {
				var bloc = el('div', {class: 'mmica-produit'}, [
					el('div', {class: 'mmica-entendu'}, ['« ' + x.texte + ' »' + (x.quantite ? ' × ' + x.quantite : '')])]);
				z.appendChild(bloc);
				listeProduits(bloc, x.texte, x.quantite || 1, w);
			});

			// Recherche libre, pour ce que l'IA n'aurait pas compris.
			var q = el('input', {type: 'text', class: 'flat minwidth200', placeholder: T.ProductSearch});
			var res = el('div', {});
			var lancer = function () {
				while (res.firstChild) {
					res.removeChild(res.firstChild);
				}
				listeProduits(res, q.value, 1, w);
			};
			q.onkeydown = function (e) {
				if (e.key === 'Enter') {
					lancer();
				}
			};
			z.appendChild(el('div', {class: 'mmica-ligne mmica-recherche'}, [q, ' ', bouton(T.Search, lancer)]));
			z.appendChild(res);
		});
	}

	/** Produits correspondant à un texte, chacun avec sa quantité et le bouton d'ajout au devis. */
	function listeProduits(conteneur, texte, quantite, w) {
		var t = el('table', {class: 'noborder centpercent'}, [el('tr', {}, [el('td', {}, ['…'])])]);
		conteneur.appendChild(t);
		api('produits', {q: texte, socid: w.socid || 0}).then(function (produits) {
			t.textContent = '';
			if (!produits.length) {
				t.appendChild(el('tr', {}, [el('td', {class: 'opacitymedium'}, [T.NoProduct])]));
			}
			produits.forEach(function (pr) {
				var cleQte = texte + '|' + pr.id;
				var qte = el('input', {type: 'number', min: '0', step: 'any', class: 'flat width50 right',
					value: w.qtes[cleQte] || quantite,
					oninput: function (e) {
						w.qtes[cleQte] = e.target.value;
						enregistrer(courant, w);
					}});
				var deja = w.ajoutes[pr.id];
				var action = !w.socid || !CONF.droits.creerDevis ? null
					: (deja ? el('span', {class: 'mmica-ajoute'}, ['✓ ' + T.Added + ' (' + deja + ')'])
						: bouton(w.devis ? T.AddToQuote : T.CreateQuoteAndAdd, function () {
							ajouterProduit(pr, qte.value);
						}, 'button butActionSmall'));
				t.appendChild(el('tr', {class: 'oddeven'}, [
					el('td', {}, [lien(pr.ref, pr.url), el('div', {class: 'small'}, [pr.libelle])]),
					el('td', {class: 'right nowraponall'}, [pr.prix_ht + ' HT']),
					el('td', {class: 'right opacitymedium'}, [pr.stock !== null ? T.Stock + ' ' + pr.stock : '']),
					el('td', {class: 'right opacitymedium small', title: T.Relevance}, [pr.pertinence]),
					el('td', {class: 'nowraponall'}, [qte, ' ', action])
				]));
			});
		}).catch(function (e) {
			t.textContent = e.message;
		});
	}

	/** Ajoute un produit au devis de travail, en créant d'abord le devis s'il n'existe pas encore. */
	function ajouterProduit(pr, qte) {
		var a = appels[courant], w = travail(courant);
		var avant = w.devis ? Promise.resolve() : creerDevis(a, w);
		avant.then(function () {
			w = travail(courant);   // creerDevis a enregistré le nouveau devis
			return api('ajouter', {devisid: w.devis, productid: pr.id, qte: qte}, true);
		}).then(function () {
			w.ajoutes[pr.id] = (parseFloat(w.ajoutes[pr.id]) || 0) + (parseFloat(qte) || 0);
			w.version = (w.version || 0) + 1;   // le devis a changé : on ne relit pas l'ancien en cache
			enregistrer(courant, w);
			rendreProjet();
			rendreProduits();
		}).catch(erreur);
	}

	// ------------------------------------------------------------------ démarrage

	construire();
	poserEtat('Connecting');
	rendreAppels();
	if (CONF.tel) {
		ouvrirManuel(CONF.tel);   // page ouverte par un logiciel de téléphonie avec le numéro de l'appelant
	}
	connecter();
});
