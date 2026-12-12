<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    mmicallassist/ajax/api.php
 * \ingroup mmicallassist
 * \brief   Point d'entrée AJAX de l'assistant d'appel : une action par requête, réponse JSON.
 *
 * Lectures en GET, écritures en POST avec le jeton CSRF de la session (contrôlé par main.inc.php).
 * Toute réponse a la forme {"ok": true, "data": …} ou {"ok": false, "erreur": "message lisible"}.
 *
 * Actions :
 *   GET  tiers       tel, nom          → tiers candidats (par numéro, puis par nom)
 *   GET  documents   socid, type       → devis / commandes / expéditions / factures du tiers
 *   GET  reference   ref               → documents dont la référence correspond
 *   GET  produits    q, socid          → produits correspondant à la phrase entendue
 *   GET  devis       id                → un devis et ses lignes
 *   POST ticket                        → ticket d'accès au flux de la téléphonie (voir assist.js)
 *   POST creer_tiers nom, tel, email, cp, ville
 *   POST creer_projet socid, titre, description
 *   POST creer_devis socid, projetid, note
 *   POST ajouter     devisid, productid, qte
 */

// Requête AJAX : ni menu, ni en-tête HTML, et pas de renouvellement du jeton CSRF à chaque appel
// (sinon la page, qui enchaîne les requêtes, se retrouverait avec un jeton périmé).
if (!defined('NOTOKENRENEWAL')) {
	define('NOTOKENRENEWAL', 1);
}
if (!defined('NOREQUIREMENU')) {
	define('NOREQUIREMENU', 1);
}
if (!defined('NOREQUIREHTML')) {
	define('NOREQUIREHTML', 1);
}
if (!defined('NOREQUIREAJAX')) {
	define('NOREQUIREAJAX', 1);
}

require_once '../env.inc.php';
require_once '../main_load.inc.php';
require_once __DIR__.'/../class/mmicallassist.class.php';

/**
 * Envoie la réponse JSON et termine.
 *
 * @param  array $corps  Contenu de la réponse
 * @param  int   $statut Code HTTP
 * @return void
 */
function mmicallassist_repondre($corps, $statut = 200)
{
	http_response_code($statut);
	header('Content-Type: application/json; charset=utf-8');
	header('Cache-Control: no-store');
	echo json_encode($corps, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	exit;
}

// Le module doit être actif et l'utilisateur autorisé à utiliser l'assistant.
if (!isModEnabled('mmicallassist') || !$user->hasRight('mmicallassist', 'use')) {
	mmicallassist_repondre(array('ok' => false, 'erreur' => $langs->trans('NotEnoughPermissions')), 403);
}

$action = GETPOST('action', 'aZ09');
$ecritures = array('ticket', 'creer_tiers', 'creer_projet', 'creer_devis', 'ajouter');
if (in_array($action, $ecritures, true) && $_SERVER['REQUEST_METHOD'] !== 'POST') {
	// Une écriture ne passe jamais en GET : un lien piégé ne doit rien pouvoir créer.
	mmicallassist_repondre(array('ok' => false, 'erreur' => 'POST requis'), 405);
}

$assistant = new MmiCallAssist($db, $user);

try {
	switch ($action) {
		case 'tiers':
			$data = $assistant->chercherTiers(GETPOST('tel', 'alphanohtml'), GETPOST('nom', 'alphanohtml'));
			break;

		case 'documents':
			$data = $assistant->documents(GETPOSTINT('socid'), GETPOST('type', 'aZ09'));
			break;

		case 'reference':
			$data = $assistant->chercherReference(GETPOST('ref', 'alphanohtml'));
			break;

		case 'produits':
			$data = $assistant->chercherProduits(GETPOST('q', 'alphanohtml'), GETPOSTINT('socid'));
			break;

		case 'devis':
			$data = $assistant->devis(GETPOSTINT('id'));
			break;

		case 'creer_tiers':
			$data = $assistant->creerTiers(array(
				'nom' => GETPOST('nom', 'alphanohtml'),
				'tel' => GETPOST('tel', 'alphanohtml'),
				'email' => GETPOST('email', 'alphanohtml'),
				'cp' => GETPOST('cp', 'alphanohtml'),
				'ville' => GETPOST('ville', 'alphanohtml'),
			));
			break;

		case 'creer_projet':
			$data = $assistant->creerProjet(GETPOSTINT('socid'), GETPOST('titre', 'alphanohtml'), GETPOST('description', 'restricthtml'));
			break;

		case 'creer_devis':
			$data = $assistant->creerDevis(GETPOSTINT('socid'), GETPOSTINT('projetid'), GETPOST('note', 'restricthtml'));
			break;

		case 'ajouter':
			$data = $assistant->ajouterProduit(GETPOSTINT('devisid'), GETPOSTINT('productid'), GETPOST('qte', 'alphanohtml'));
			break;

		case 'ticket':
			$data = mmicallassist_ticket($user);
			break;

		default:
			mmicallassist_repondre(array('ok' => false, 'erreur' => 'Action inconnue'), 400);
	}
} catch (MmiCallAssistException $e) {
	// Erreur prévue (droit manquant, champ vide…) : message destiné à l'utilisateur.
	mmicallassist_repondre(array('ok' => false, 'erreur' => $e->getMessage()), 422);
} catch (Throwable $e) {
	// Erreur imprévue : détail au journal, message générique à l'écran.
	dol_syslog('mmicallassist '.$action.' : '.$e->getMessage(), LOG_ERR);
	mmicallassist_repondre(array('ok' => false, 'erreur' => $langs->trans('Error')), 500);
}

mmicallassist_repondre(array('ok' => true, 'data' => $data));


/**
 * Demande au standard un ticket d'accès au flux des appels en direct.
 *
 * La clé de la société reste sur le serveur Dolibarr ; le navigateur ne reçoit que le ticket (usage unique,
 * une minute) et l'adresse du flux WebSocket. Le standard ne diffuse sur ce flux que les appels de la société
 * à laquelle la clé appartient.
 *
 * @param  User  $user Utilisateur connecté (son identifiant est transmis pour la traçabilité côté standard)
 * @return array       ticket, ws
 * @throws MmiCallAssistException
 */
function mmicallassist_ticket($user)
{
	global $langs;
	require_once DOL_DOCUMENT_ROOT.'/core/lib/geturl.lib.php';

	$base = rtrim(getDolGlobalString('MMICALLASSIST_STANDARD_URL'), '/');
	$cle = getDolGlobalString('MMICALLASSIST_KEY');
	if ($base === '' || $cle === '') {
		throw new MmiCallAssistException($langs->trans('MMICallAssistNotConfigured'));
	}

	$corps = json_encode(array('utilisateur' => $user->login));
	$entetes = array('Content-Type: application/json', 'Authorization: Bearer '.$cle);
	// localurl = 2 : adresse interne admise (standard sur le réseau privé, ou banc de test local).
	$r = getURLContent($base.'/ext/jeton', 'POSTALREADYFORMATED', $corps, 1, $entetes, array('https', 'http'), 2);

	$code = isset($r['http_code']) ? (int) $r['http_code'] : 0;
	$rep = json_decode(isset($r['content']) ? $r['content'] : '', true);
	if ($code !== 200 || !is_array($rep) || empty($rep['ticket']) || empty($rep['ws'])) {
		dol_syslog('mmicallassist ticket refusé par le standard : HTTP '.$code, LOG_WARNING);
		throw new MmiCallAssistException($langs->trans('MMICallAssistStandardRefused', $code));
	}
	// Le flux doit être chiffré, sauf banc de test sur le poste lui-même.
	if (!preg_match('#^wss://#', $rep['ws']) && !preg_match('#^ws://(127\.0\.0\.1|localhost)[:/]#', $rep['ws'])) {
		throw new MmiCallAssistException($langs->trans('MMICallAssistStandardRefused', 'ws'));
	}
	return array('ticket' => (string) $rep['ticket'], 'ws' => (string) $rep['ws']);
}
