<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    mmicallassist/assist.php
 * \ingroup mmicallassist
 * \brief   Page de l'assistant d'appel.
 *
 * La page ne fait que poser le cadre : tout le contenu est construit par js/assist.js, à partir du flux
 * de la téléphonie (transcription et pistes extraites par l'IA) et des réponses de ajax/api.php.
 * Elle peut aussi servir sans téléphonie : on saisit un numéro, et l'assistant cherche le client.
 *
 * Paramètre facultatif : tel (numéro de l'appelant), pour ouvrir la page depuis un logiciel de téléphonie
 * qui sait lancer une adresse à la sonnerie.
 */

require_once 'env.inc.php';
require_once 'main_load.inc.php';

if (!isModEnabled('mmicallassist') || !$user->hasRight('mmicallassist', 'use')) {
	accessforbidden();
}

$langs->loadLangs(array('companies', 'propal', 'orders', 'sendings', 'bills', 'projects', 'products'));

// Textes de l'interface, traduits ici et passés au script : une seule source, le fichier de langue.
$cles = array(
	'Connecting', 'Connected', 'Disconnected', 'NotConfigured', 'NoCall', 'CallEnded', 'Incoming', 'Outgoing',
	'HiddenNumber', 'Caller', 'Advisor', 'AiAdvice', 'Transcript', 'ManualNumber', 'Search', 'Client',
	'Candidates', 'ByPhone', 'ByName', 'ThisIsTheClient', 'Change', 'NoCandidate', 'CreateClient',
	'CreateTheClient', 'Name', 'Phone', 'Email', 'Zip', 'Town', 'Request', 'Intention', 'Reference',
	'Quotes', 'Orders', 'Shipments', 'Invoices', 'NoDocument', 'InProgress', 'UseThisQuote', 'ProjectAndQuote',
	'ProjectTitle', 'CreateProject', 'CreateQuote', 'Quote', 'Lines', 'Total', 'ProductsHeard', 'NoProductHeard',
	'AddToQuote', 'CreateQuoteAndAdd', 'Added', 'ProductSearch', 'Stock', 'ChooseClientFirst', 'Summary',
	'NotDraft', 'Project', 'Contact', 'Relevance', 'NoProduct', 'Assistant', 'System',
);
$textes = array();
foreach ($cles as $c) {
	$textes[$c] = $langs->transnoentitiesnoconv('MMICallAssistJs'.$c);
}

$config = array(
	'api' => dol_buildpath('/mmicallassist/ajax/api.php', 1),
	'token' => newToken(),
	'tel' => GETPOST('tel', 'alphanohtml'),
	'droits' => array(
		'creerTiers' => (bool) $user->hasRight('societe', 'creer'),
		'creerProjet' => (bool) $user->hasRight('projet', 'creer'),
		'creerDevis' => (bool) $user->hasRight('propal', 'creer'),
	),
	'textes' => $textes,
);

llxHeader('', $langs->trans('MMICallAssistTitle'), '', '', 0, 0,
	array('/mmicallassist/js/assist.js'), array('/mmicallassist/css/assist.css'));

print load_fiche_titre($langs->trans('MMICallAssistTitle'), '', 'phoning');

// Le script lit sa configuration dans cet attribut (JSON échappé : aucune donnée n'est injectée en HTML brut).
print '<div id="mmicallassist" data-config="'.dol_escape_htmltag(json_encode($config, JSON_UNESCAPED_UNICODE)).'">';
print '<noscript>'.$langs->trans('MMICallAssistNeedsJs').'</noscript>';
print '</div>';

llxFooter();
$db->close();
