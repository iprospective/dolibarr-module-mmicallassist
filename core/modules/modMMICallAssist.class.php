<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \defgroup   mmicallassist     Module MMICallAssist
 * \brief      Assistant d'appel en direct : suit la transcription d'un appel en cours et propose,
 *             au fil de la conversation, les actions Dolibarr utiles (client, documents, projet, devis, produits).
 * \file       mmicallassist/core/modules/modMMICallAssist.class.php
 * \ingroup    mmicallassist
 */

include_once DOL_DOCUMENT_ROOT.'/core/modules/DolibarrModules.class.php';

/**
 * Descripteur du module MMICallAssist.
 *
 * Le module n'a pas de table : il lit et écrit les objets natifs de Dolibarr (tiers, devis, projets…)
 * avec les droits de l'utilisateur connecté. Son seul droit propre ouvre la page de l'assistant.
 */
class modMMICallAssist extends DolibarrModules
{
	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		global $langs, $conf;

		$this->db = $db;

		// Identité du module (437831 : suite de la plage des modules mmi).
		$this->numero = 437831;
		$this->rights_class = 'mmicallassist';
		$this->family = 'crm';
		$this->module_position = '91';
		$this->name = preg_replace('/^mod/i', '', get_class($this));
		$this->description = 'MMICallAssistDescription';
		$this->descriptionlong = 'MMICallAssistDescription';
		$this->editor_name = 'iProspective';
		$this->editor_url = 'https://www.iprospective.fr';
		$this->version = '0.1.0';
		$this->const_name = 'MAIN_MODULE_'.strtoupper($this->name);
		$this->picto = 'phoning';

		$this->module_parts = array(
			'triggers' => 0,
			'hooks' => array(),
			'moduleforexternal' => 0,
		);

		$this->dirs = array();
		$this->config_page_url = array('setup.php@mmicallassist');
		$this->hidden = false;

		// mmicommon fournit la page de réglages ; les autres modules sont ceux dont l'assistant manipule les objets.
		$this->depends = array('modSociete', 'modMMICommon');
		$this->requiredby = array();
		$this->conflictwith = array();
		$this->langfiles = array('mmicallassist@mmicallassist');
		$this->phpmin = array(7, 4);
		$this->need_dolibarr_version = array(19, -3);

		$this->const = array();
		$this->tabs = array();
		$this->dictionaries = array();
		$this->boxes = array();
		$this->cronjobs = array();

		// Droits : un seul, celui d'ouvrir l'assistant. Chaque action reste soumise au droit natif
		// correspondant (créer un tiers, lire les factures, créer un devis…), vérifié côté serveur.
		$this->rights = array();
		$r = 0;
		$this->rights[$r][0] = $this->numero.'01';
		$this->rights[$r][1] = 'Utiliser l\'assistant d\'appel';
		$this->rights[$r][4] = 'use';

		// Menu : une entrée en haut, visible par qui a le droit d'utiliser l'assistant.
		$this->menu = array();
		$r = 0;
		$this->menu[$r++] = array(
			'fk_menu' => '',
			'type' => 'top',
			'titre' => 'MMICallAssistMenu',
			'prefix' => img_picto('', 'phoning', 'class="pictofixedwidth valignmiddle"'),
			'mainmenu' => 'mmicallassist',
			'leftmenu' => '',
			'url' => '/mmicallassist/assist.php',
			'langs' => 'mmicallassist@mmicallassist',
			'position' => 1000 + $r,
			'enabled' => 'isModEnabled("mmicallassist")',
			'perms' => '$user->hasRight("mmicallassist", "use")',
			'target' => '',
			'user' => 0,
		);
	}

	/**
	 * Activation : constantes par défaut (réglages du module), droits et menus.
	 *
	 * @param  string $options Options
	 * @return int             1 si OK, <=0 sinon
	 */
	public function init($options = '')
	{
		// Les réglages par défaut viennent de la même source que la page de configuration.
		$arrayofparameters = array();
		require __DIR__.'/../parameters.inc.php';
		$lib = __DIR__.'/../../../mmicommon/lib/mmi_parameters.lib.php';
		if (is_file($lib)) {
			require_once $lib;
			$this->const = mmi_parameters_merge_const($this->const, $arrayofparameters);
		} else {
			foreach ($arrayofparameters as $name => $param) {
				if (isset($param['default']) && (!isset($param['type']) || $param['type'] !== 'separator')) {
					$this->const[] = array($name, 'chaine', (string) $param['default'], '', 0, 'current', 0);
				}
			}
		}

		$this->remove($options);
		return $this->_init(array(), $options);
	}

	/**
	 * Désactivation : rien à nettoyer (le module n'a pas de données propres).
	 *
	 * @param  string $options Options
	 * @return int             1 si OK
	 */
	public function remove($options = '')
	{
		return $this->_remove(array(), $options);
	}
}
