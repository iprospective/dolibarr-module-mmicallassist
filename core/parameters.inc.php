<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    mmicallassist/core/parameters.inc.php
 * \ingroup mmicallassist
 * \brief   Réglages du module : source unique pour la page de configuration et pour l'activation
 *          (les valeurs « default » sont posées à l'activation par le descripteur).
 */

$arrayofparameters = array(
	// Adresse de l'application de téléphonie (« standard ») qui diffuse la transcription des appels.
	// Le module lui demande un ticket côté serveur, puis le navigateur ouvre le flux WebSocket qu'elle indique.
	'MMICALLASSIST_STANDARD_URL'=>array('type'=>'string', 'enabled'=>1, 'default'=>'https://standard.iprospective.fr'),
	// Clé de la société, délivrée par le standard. Elle ne quitte jamais le serveur Dolibarr :
	// le navigateur ne reçoit qu'un ticket à usage unique, valable une minute.
	'MMICALLASSIST_KEY'=>array('type'=>'securekey', 'enabled'=>1, 'default'=>''),
	// Nombre de documents listés par type (devis, commandes, expéditions, factures).
	'MMICALLASSIST_DOCS_LIMIT'=>array('type'=>'string', 'enabled'=>1, 'default'=>'8'),
	// Nombre de produits proposés pour chaque produit entendu dans la conversation.
	'MMICALLASSIST_PRODUCTS_LIMIT'=>array('type'=>'string', 'enabled'=>1, 'default'=>'4'),
	// Type de tiers créé depuis l'assistant : 1 client, 2 prospect, 3 client et prospect.
	'MMICALLASSIST_NEW_THIRDPARTY_TYPE'=>array('type'=>'string', 'enabled'=>1, 'default'=>'1'),
);
