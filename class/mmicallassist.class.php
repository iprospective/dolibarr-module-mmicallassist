<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    mmicallassist/class/mmicallassist.class.php
 * \ingroup mmicallassist
 * \brief   Logique de l'assistant d'appel : recherches et créations dans Dolibarr.
 *
 * Toutes les opérations passent par les classes natives de Dolibarr (Societe, Propal, Project…),
 * jamais par une écriture SQL directe : triggers, numérotation et contrôles restent ceux de Dolibarr.
 * Les lectures se limitent à l'entité courante et, si l'utilisateur ne voit que ses clients,
 * aux tiers dont il est commercial — la même règle que les listes natives.
 *
 * Les contrôles de droits sont faits ici, au plus près des données : un appelant (ajax/api.php,
 * test, autre module) ne peut pas les oublier.
 */

require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/price.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/functions2.lib.php';

/**
 * Erreur métier destinée à l'utilisateur (message traduit, affiché tel quel dans l'assistant).
 */
class MmiCallAssistException extends Exception
{
}

/**
 * Assistant d'appel : un objet par requête, lié à l'utilisateur connecté.
 */
class MmiCallAssist
{
	/** @var DoliDB */
	protected $db;

	/** @var User */
	protected $user;

	/**
	 * Les types de documents que l'assistant sait chercher. Pour chacun :
	 *  - table, classe et fichier de la classe Dolibarr ;
	 *  - droit de lecture natif (module, permission) ;
	 *  - colonne de date affichée, colonne de montant (null si le document n'en a pas) ;
	 *  - statuts « en cours » : listés en premier, car c'est d'eux qu'on parle le plus souvent au téléphone ;
	 *  - nom de l'élément pour getEntity() (partage multisociété).
	 */
	const TYPES = array(
		'devis' => array(
			'table' => 'propal', 'classe' => 'Propal', 'fichier' => '/comm/propal/class/propal.class.php',
			'droit' => array('propal', 'lire'), 'date' => 'datep', 'montant' => 'total_ttc',
			'statut' => 'fk_statut', 'en_cours' => array(0, 1), 'entite' => 'propal',
		),
		'commande' => array(
			'table' => 'commande', 'classe' => 'Commande', 'fichier' => '/commande/class/commande.class.php',
			'droit' => array('commande', 'lire'), 'date' => 'date_commande', 'montant' => 'total_ttc',
			'statut' => 'fk_statut', 'en_cours' => array(0, 1, 2), 'entite' => 'commande',
		),
		'expedition' => array(
			'table' => 'expedition', 'classe' => 'Expedition', 'fichier' => '/expedition/class/expedition.class.php',
			'droit' => array('expedition', 'lire'), 'date' => 'date_creation', 'montant' => null,
			'statut' => 'fk_statut', 'en_cours' => array(0, 1), 'entite' => 'expedition',
		),
		'facture' => array(
			'table' => 'facture', 'classe' => 'Facture', 'fichier' => '/compta/facture/class/facture.class.php',
			'droit' => array('facture', 'lire'), 'date' => 'datef', 'montant' => 'total_ttc',
			'statut' => 'fk_statut', 'en_cours' => array(0, 1), 'entite' => 'invoice',
		),
	);

	/**
	 * Mots ignorés quand on cherche un produit à partir d'une phrase entendue (« deux pompes pour la piscine »).
	 */
	const MOTS_VIDES = array(
		'les', 'des', 'une', 'pour', 'avec', 'sans', 'dans', 'sur', 'aux', 'par', 'qui', 'que', 'est', 'son', 'ses',
		'mon', 'mes', 'votre', 'vos', 'notre', 'nos', 'cette', 'ces', 'cet', 'pas', 'plus', 'tres', 'très', 'deux',
		'trois', 'quatre', 'cinq', 'piece', 'pièce', 'pieces', 'pièces', 'modele', 'modèle', 'genre', 'type', 'truc',
	);

	/**
	 * @param DoliDB $db   Base de données
	 * @param User   $user Utilisateur connecté (ses droits s'appliquent à tout)
	 */
	public function __construct($db, $user)
	{
		$this->db = $db;
		$this->user = $user;
	}

	// ------------------------------------------------------------------ outils

	/**
	 * Ramène un numéro de téléphone à ses chiffres significatifs pour comparer des écritures différentes
	 * (« +33 6 12 34 56 78 », « 06.12.34.56.78 », « 0033612345678 » donnent tous « 612345678 »).
	 *
	 * On garde les 9 derniers chiffres : c'est le numéro national français sans le 0, et c'est assez long
	 * pour qu'une coïncidence entre deux numéros étrangers reste improbable.
	 *
	 * @param  string $tel Numéro tel que saisi ou transmis par la téléphonie
	 * @return string      Les 9 derniers chiffres, ou '' si le numéro est trop court pour être fiable
	 */
	public static function telCle($tel)
	{
		$chiffres = preg_replace('/\D+/', '', (string) $tel);
		if (strlen($chiffres) < 9) {
			return '';
		}
		return substr($chiffres, -9);
	}

	/**
	 * Expression SQL qui retire d'une colonne téléphone les séparateurs usuels, puis en garde les 9 derniers
	 * caractères : la même clé que telCle(), calculée côté base.
	 *
	 * @param  string $colonne Colonne SQL (déjà qualifiée, ex. « s.phone »)
	 * @return string          Expression SQL
	 */
	protected static function sqlTelCle($colonne)
	{
		$e = $colonne;
		foreach (array(' ', '.', '-', '/', '(', ')', '+') as $c) {
			$e = "REPLACE(".$e.", '".$c."', '')";
		}
		return "RIGHT(".$e.", 9)";
	}

	/**
	 * Découpe une phrase en mots de recherche : minuscules, sans mots vides ni mots de moins de 3 lettres
	 * (sauf les nombres, qui comptent souvent dans une référence ou une puissance : « 9 kW », « 50 m3 »).
	 *
	 * @param  string   $texte Phrase entendue ou saisie
	 * @return string[]        Mots retenus (8 au plus, sans doublon)
	 */
	public static function motsRecherche($texte)
	{
		// Tout ce qui n'est ni lettre ni chiffre sépare deux mots (ponctuation, apostrophes, tirets).
		$texte = preg_replace('/[^\p{L}\p{N}]+/u', ' ', dol_strtolower((string) $texte));
		$mots = array();
		foreach (preg_split('/\s+/u', $texte) as $m) {
			$m = trim($m);
			if ($m === '' || in_array($m, self::MOTS_VIDES, true)) {
				continue;
			}
			if (dol_strlen($m) < 3 && !preg_match('/\d/', $m)) {
				continue;
			}
			// Singulier : « pompes » doit retrouver « Pompe » (s ou x final des mots de plus de 4 lettres).
			if (dol_strlen($m) > 4 && preg_match('/[sx]$/u', $m)) {
				$m = dol_substr($m, 0, dol_strlen($m) - 1);
			}
			$mots[$m] = $m;
		}
		return array_slice(array_values($mots), 0, 8);
	}

	/**
	 * Vérifie un droit natif et lève une erreur lisible s'il manque.
	 *
	 * @param  string $module     Module Dolibarr (ex. « propal »)
	 * @param  string $permission Permission (ex. « creer »)
	 * @return void
	 * @throws MmiCallAssistException
	 */
	protected function exigerDroit($module, $permission)
	{
		global $langs;
		if (!$this->user->hasRight($module, $permission)) {
			throw new MmiCallAssistException($langs->trans('MMICallAssistNotAllowed', $module.' / '.$permission));
		}
	}

	/**
	 * Restriction des tiers visibles : un utilisateur sans le droit « voir tous les clients » ne voit que ceux
	 * dont il est commercial, comme dans les listes natives de Dolibarr.
	 *
	 * @param  string $alias Alias SQL de la table des tiers
	 * @return string        Condition SQL à ajouter (commence par « AND »), ou chaîne vide
	 */
	protected function sqlTiersVisibles($alias)
	{
		if ($this->user->hasRight('societe', 'client', 'voir')) {
			return '';
		}
		return " AND EXISTS (SELECT 1 FROM ".MAIN_DB_PREFIX."societe_commerciaux sc"
			." WHERE sc.fk_soc = ".$alias.".rowid AND sc.fk_user = ".((int) $this->user->id).")";
	}

	/**
	 * Charge un tiers en vérifiant qu'il est visible par l'utilisateur.
	 *
	 * @param  int     $socid Identifiant du tiers
	 * @return Societe
	 * @throws MmiCallAssistException
	 */
	protected function tiers($socid)
	{
		global $langs;
		$sql = "SELECT s.rowid FROM ".MAIN_DB_PREFIX."societe s"
			." WHERE s.rowid = ".((int) $socid)." AND s.entity IN (".getEntity('societe').")"
			.$this->sqlTiersVisibles('s');
		$res = $this->db->query($sql);
		if (!$res || !$this->db->num_rows($res)) {
			throw new MmiCallAssistException($langs->trans('MMICallAssistUnknownThirdparty'));
		}
		$soc = new Societe($this->db);
		$soc->fetch((int) $socid);
		return $soc;
	}

	/**
	 * Résumé d'un tiers pour l'assistant (pas plus que ce que l'écran affiche).
	 *
	 * @param  object $o Ligne SQL (rowid, nom, code_client, zip, town, phone, email, client)
	 * @return array
	 */
	protected function resumeTiers($o)
	{
		return array(
			'id' => (int) $o->rowid,
			'nom' => (string) $o->nom,
			'code_client' => (string) $o->code_client,
			'cp' => (string) $o->zip,
			'ville' => (string) $o->town,
			'tel' => (string) $o->phone,
			'email' => (string) $o->email,
			'client' => (int) $o->client,
			'url' => DOL_URL_ROOT.'/societe/card.php?socid='.((int) $o->rowid),
		);
	}

	// ------------------------------------------------------------------ client

	/**
	 * Cherche le tiers au téléphone : d'abord par le numéro (fiche du tiers, ou l'un de ses contacts),
	 * puis par le nom entendu dans la conversation. Les correspondances par numéro sont les plus sûres
	 * et viennent en premier.
	 *
	 * @param  string $tel Numéro de l'appelant (peut être vide : numéro masqué)
	 * @param  string $nom Nom ou société entendus (peut être vide)
	 * @return array       Liste de tiers, chacun avec « raison » (tel|nom) et « contact » éventuel
	 * @throws MmiCallAssistException
	 */
	public function chercherTiers($tel, $nom)
	{
		$this->exigerDroit('societe', 'lire');
		$resultats = array();
		$entites = getEntity('societe');
		$champs = "s.rowid, s.nom, s.code_client, s.zip, s.town, s.phone, s.email, s.client";

		// 1. Par le numéro : fiche du tiers…
		$cle = self::telCle($tel);
		if ($cle !== '') {
			$cleSql = "'".$this->db->escape($cle)."'";
			$sql = "SELECT ".$champs.", '' AS contact FROM ".MAIN_DB_PREFIX."societe s"
				." WHERE s.entity IN (".$entites.") AND s.status = 1"
				." AND (".self::sqlTelCle('s.phone')." = ".$cleSql.")"
				.$this->sqlTiersVisibles('s')
				// … puis ses contacts (fixe, mobile, personnel) : on remonte le tiers, en nommant le contact.
				." UNION SELECT ".$champs.", CONCAT_WS(' ', sp.firstname, sp.lastname) AS contact"
				." FROM ".MAIN_DB_PREFIX."socpeople sp"
				." INNER JOIN ".MAIN_DB_PREFIX."societe s ON s.rowid = sp.fk_soc"
				." WHERE s.entity IN (".$entites.") AND s.status = 1 AND sp.statut = 1"
				." AND (".self::sqlTelCle('sp.phone')." = ".$cleSql
				." OR ".self::sqlTelCle('sp.phone_mobile')." = ".$cleSql
				." OR ".self::sqlTelCle('sp.phone_perso')." = ".$cleSql.")"
				.$this->sqlTiersVisibles('s')
				." LIMIT 10";
			$res = $this->db->query($sql);
			if ($res) {
				while ($o = $this->db->fetch_object($res)) {
					$t = $this->resumeTiers($o);
					$t['raison'] = 'tel';
					$t['contact'] = (string) $o->contact;
					$resultats[$t['id']] = isset($resultats[$t['id']]) ? $resultats[$t['id']] : $t;
				}
			}
		}

		// 2. Par le nom entendu : chaque mot doit apparaître dans le nom du tiers ou d'un de ses contacts.
		$mots = self::motsRecherche($nom);
		if ($mots) {
			$conds = array();
			foreach ($mots as $m) {
				$like = "'%".$this->db->escape($this->db->escapeforlike($m))."%'";
				$conds[] = "(s.nom LIKE ".$like." OR s.name_alias LIKE ".$like
					." OR EXISTS (SELECT 1 FROM ".MAIN_DB_PREFIX."socpeople sp WHERE sp.fk_soc = s.rowid"
					." AND (sp.lastname LIKE ".$like." OR sp.firstname LIKE ".$like.")))";
			}
			$sql = "SELECT ".$champs." FROM ".MAIN_DB_PREFIX."societe s"
				." WHERE s.entity IN (".$entites.") AND s.status = 1 AND ".implode(' AND ', $conds)
				.$this->sqlTiersVisibles('s')
				." ORDER BY s.tms DESC LIMIT 10";
			$res = $this->db->query($sql);
			if ($res) {
				while ($o = $this->db->fetch_object($res)) {
					if (isset($resultats[(int) $o->rowid])) {
						continue;   // déjà trouvé par le numéro : la raison la plus forte reste affichée
					}
					$t = $this->resumeTiers($o);
					$t['raison'] = 'nom';
					$t['contact'] = '';
					$resultats[$t['id']] = $t;
				}
			}
		}

		return array_values($resultats);
	}

	/**
	 * Crée le tiers entendu au téléphone. La numérotation du code client est celle de Dolibarr.
	 *
	 * @param  array $d Champs : nom (obligatoire), tel, email, cp, ville
	 * @return array    Le tiers créé (même forme que chercherTiers)
	 * @throws MmiCallAssistException
	 */
	public function creerTiers($d)
	{
		global $langs, $mysoc;
		$this->exigerDroit('societe', 'creer');

		$nom = trim((string) (isset($d['nom']) ? $d['nom'] : ''));
		if ($nom === '') {
			throw new MmiCallAssistException($langs->trans('MMICallAssistNameRequired'));
		}
		$email = trim((string) (isset($d['email']) ? $d['email'] : ''));
		if ($email !== '' && !isValidEmail($email)) {
			throw new MmiCallAssistException($langs->trans('ErrorBadEMail', $email));
		}

		$soc = new Societe($this->db);
		$soc->name = $nom;
		$soc->phone = trim((string) (isset($d['tel']) ? $d['tel'] : ''));
		$soc->email = $email;
		$soc->zip = trim((string) (isset($d['cp']) ? $d['cp'] : ''));
		$soc->town = trim((string) (isset($d['ville']) ? $d['ville'] : ''));
		$soc->country_id = $mysoc->country_id;          // le pays de la société, comme le formulaire natif
		$soc->client = (int) getDolGlobalInt('MMICALLASSIST_NEW_THIRDPARTY_TYPE', 1);
		$soc->code_client = -1;                         // -1 : code attribué par le module de numérotation
		$soc->status = 1;

		$this->db->begin();
		$id = $soc->create($this->user);
		if ($id <= 0) {
			$this->db->rollback();
			throw new MmiCallAssistException($soc->error ? $soc->error : implode(', ', $soc->errors));
		}
		// Le créateur devient commercial du tiers : sinon, sans « voir tous les clients », il le perdrait de vue.
		if (!$this->user->hasRight('societe', 'client', 'voir')) {
			$soc->add_commercial($this->user, $this->user->id);
		}
		$this->db->commit();

		$soc->fetch($id);
		return array(
			'id' => (int) $soc->id, 'nom' => $soc->name, 'code_client' => (string) $soc->code_client,
			'cp' => (string) $soc->zip, 'ville' => (string) $soc->town, 'tel' => (string) $soc->phone,
			'email' => (string) $soc->email, 'client' => (int) $soc->client, 'raison' => 'cree', 'contact' => '',
			'url' => DOL_URL_ROOT.'/societe/card.php?socid='.((int) $soc->id),
		);
	}

	// ------------------------------------------------------------------ documents

	/**
	 * Liste les documents d'un type pour un tiers : ceux « en cours » d'abord, puis les plus récents.
	 *
	 * @param  int    $socid Tiers
	 * @param  string $type  devis | commande | expedition | facture
	 * @return array         Documents (ref, date, montant, statut lisible, en_cours, url)
	 * @throws MmiCallAssistException
	 */
	public function documents($socid, $type)
	{
		$conf = $this->typeDocument($type);
		$this->tiers($socid);   // vérifie que le tiers est visible
		$limite = max(1, min(30, getDolGlobalInt('MMICALLASSIST_DOCS_LIMIT', 8)));
		$enCours = implode(',', array_map('intval', $conf['en_cours']));

		$sql = "SELECT d.rowid, (d.".$conf['statut']." IN (".$enCours.")) AS en_cours"
			." FROM ".MAIN_DB_PREFIX.$conf['table']." d"
			." WHERE d.fk_soc = ".((int) $socid)." AND d.entity IN (".getEntity($conf['entite']).")"
			." ORDER BY en_cours DESC, d.".$conf['date']." DESC, d.rowid DESC"
			." LIMIT ".$limite;
		return $this->lireDocuments($type, $sql);
	}

	/**
	 * Cherche un document par sa référence, tous types confondus (« j'appelle pour la commande CO2412-0031 »).
	 * La recherche porte aussi sur la référence client, souvent celle que l'appelant a sous les yeux.
	 *
	 * @param  string $ref Référence entendue (au moins 4 caractères)
	 * @return array       Documents trouvés, chacun avec son type
	 */
	public function chercherReference($ref)
	{
		$ref = trim((string) $ref);
		if (dol_strlen($ref) < 4) {
			return array();
		}
		$like = "'%".$this->db->escape($this->db->escapeforlike($ref))."%'";
		$trouves = array();
		foreach (self::TYPES as $type => $conf) {
			if (!$this->user->hasRight($conf['droit'][0], $conf['droit'][1])) {
				continue;   // pas de droit de lecture sur ce type : on n'en montre rien
			}
			$refClient = $type === 'expedition' ? 'ref_customer' : 'ref_client';
			$sql = "SELECT d.rowid, (d.".$conf['statut']." IN (".implode(',', array_map('intval', $conf['en_cours'])).")) AS en_cours"
				." FROM ".MAIN_DB_PREFIX.$conf['table']." d"
				." INNER JOIN ".MAIN_DB_PREFIX."societe s ON s.rowid = d.fk_soc"
				." WHERE d.entity IN (".getEntity($conf['entite']).")"
				." AND (d.ref LIKE ".$like." OR d.".$refClient." LIKE ".$like.")"
				.$this->sqlTiersVisibles('s')
				." ORDER BY d.rowid DESC LIMIT 5";
			foreach ($this->lireDocuments($type, $sql) as $doc) {
				$trouves[] = $doc;
			}
		}
		return $trouves;
	}

	/**
	 * Configuration d'un type de document, après contrôle du droit de lecture.
	 *
	 * @param  string $type Type demandé
	 * @return array
	 * @throws MmiCallAssistException
	 */
	protected function typeDocument($type)
	{
		global $langs;
		if (!isset(self::TYPES[$type])) {
			throw new MmiCallAssistException($langs->trans('MMICallAssistUnknownType'));
		}
		$conf = self::TYPES[$type];
		$this->exigerDroit($conf['droit'][0], $conf['droit'][1]);
		return $conf;
	}

	/**
	 * Exécute une requête qui renvoie des identifiants de documents, et charge chaque document par sa classe
	 * Dolibarr : le statut affiché est alors exactement celui de la fiche (libellé et pastille).
	 *
	 * @param  string $type Type de document
	 * @param  string $sql  Requête (colonnes rowid, en_cours)
	 * @return array
	 */
	protected function lireDocuments($type, $sql)
	{
		global $langs;
		// Les libellés de statut viennent des fichiers de langue de chaque module.
		$langs->loadLangs(array('propal', 'orders', 'sendings', 'bills'));
		$conf = self::TYPES[$type];
		require_once DOL_DOCUMENT_ROOT.$conf['fichier'];
		$classe = $conf['classe'];

		$docs = array();
		$res = $this->db->query($sql);
		if (!$res) {
			dol_syslog(__METHOD__.' '.$this->db->lasterror(), LOG_ERR);
			return $docs;
		}
		while ($o = $this->db->fetch_object($res)) {
			$doc = new $classe($this->db);
			if ($doc->fetch((int) $o->rowid) <= 0) {
				continue;
			}
			// Date du document : celle du devis, de la commande ou de la facture ; création pour une expédition.
			$date = $type === 'expedition' ? $doc->date_creation : $doc->date;
			$docs[] = array(
				'type' => $type,
				'id' => (int) $doc->id,
				'ref' => (string) $doc->ref,
				'ref_client' => (string) ($type === 'expedition' ? $doc->ref_customer : $doc->ref_client),
				'socid' => (int) $doc->socid,
				'date' => $date ? dol_print_date($date, 'day') : '',
				'montant' => $conf['montant'] ? price($doc->total_ttc, 0, '', 1, -1, -1, 'auto') : '',
				'statut' => dol_string_nohtmltag($doc->getLibStatut(1)),
				'en_cours' => (bool) $o->en_cours,
				'brouillon' => ((int) $doc->statut) === 0,
				'url' => $this->urlDocument($type, $doc->id),
			);
		}
		return $docs;
	}

	/**
	 * Adresse de la fiche d'un document.
	 *
	 * @param  string $type Type de document
	 * @param  int    $id   Identifiant
	 * @return string
	 */
	protected function urlDocument($type, $id)
	{
		$pages = array(
			'devis' => '/comm/propal/card.php?id=', 'commande' => '/commande/card.php?id=',
			'expedition' => '/expedition/card.php?id=', 'facture' => '/compta/facture/card.php?id=',
		);
		return DOL_URL_ROOT.$pages[$type].((int) $id);
	}

	// ------------------------------------------------------------------ produits

	/**
	 * Cherche les produits correspondant à une phrase entendue (« une pompe à chaleur de 9 kW »).
	 *
	 * Chaque mot retenu rapporte un point s'il figure dans la référence, le libellé ou le code-barres ;
	 * on garde les produits qui en réunissent au moins la moitié, les meilleurs d'abord. Une phrase dite
	 * au téléphone ne reprend jamais le libellé exact : exiger tous les mots ne trouverait presque rien.
	 *
	 * @param  string $texte  Phrase ou mots-clés
	 * @param  int    $socid  Tiers (facultatif) : le prix affiché est alors le sien (niveau de prix, prix client)
	 * @param  int    $limite Nombre de produits rendus
	 * @return array
	 * @throws MmiCallAssistException
	 */
	public function chercherProduits($texte, $socid = 0, $limite = 0)
	{
		global $mysoc;
		$this->exigerDroit('produit', 'lire');
		$mots = self::motsRecherche($texte);
		if (!$mots) {
			return array();
		}
		if ($limite <= 0) {
			$limite = max(1, min(20, getDolGlobalInt('MMICALLASSIST_PRODUCTS_LIMIT', 4)));
		}

		$points = array();
		foreach ($mots as $m) {
			$e = $this->db->escape($m);
			if (preg_match('/^\d+$/', $m)) {
				// Un nombre (« 9 » kW, « 50 » m3) ne compte que s'il figure seul dans le libellé : sinon il se
				// retrouverait dans presque toutes les références (PI-04396…).
				$points[] = "(CASE WHEN p.label REGEXP '(^|[^0-9,.])".$e."([^0-9,.]|$)' THEN 1 ELSE 0 END)";
				continue;
			}
			$like = "'%".$this->db->escape($this->db->escapeforlike($m))."%'";
			$points[] = "(CASE WHEN p.ref LIKE ".$like." OR p.label LIKE ".$like
				." OR p.barcode = '".$e."' THEN 1 ELSE 0 END)";
		}
		// Départage : le produit dont le libellé COMMENCE par le premier mot dit (« pompe » à chaleur) passe
		// devant celui qui le cite plus loin (« moniteur pour pompe à chaleur »).
		$debut = "(CASE WHEN p.label LIKE '".$this->db->escape($this->db->escapeforlike($mots[0]))."%' THEN 1 ELSE 0 END)";
		$seuil = (int) ceil(count($mots) / 2);
		$sql = "SELECT p.rowid, (".implode(' + ', $points).") AS score"
			." FROM ".MAIN_DB_PREFIX."product p"
			." WHERE p.entity IN (".getEntity('product').") AND p.tosell = 1"
			." HAVING score >= ".$seuil
			." ORDER BY score DESC, ".$debut." DESC, CHAR_LENGTH(p.label) ASC"
			." LIMIT ".((int) $limite);

		$acheteur = $socid > 0 ? $this->tiers($socid) : null;
		$produits = array();
		$res = $this->db->query($sql);
		if (!$res) {
			dol_syslog(__METHOD__.' '.$this->db->lasterror(), LOG_ERR);
			return $produits;
		}
		while ($o = $this->db->fetch_object($res)) {
			$p = new Product($this->db);
			if ($p->fetch((int) $o->rowid) <= 0) {
				continue;
			}
			$prix = $acheteur ? $p->getSellPrice($mysoc, $acheteur) : array('pu_ht' => $p->price, 'pu_ttc' => $p->price_ttc);
			$produits[] = array(
				'id' => (int) $p->id,
				'ref' => (string) $p->ref,
				'libelle' => (string) $p->label,
				'prix_ht' => price($prix['pu_ht'], 0, '', 1, -1, -1, 'auto'),
				'prix_ttc' => price($prix['pu_ttc'], 0, '', 1, -1, -1, 'auto'),
				// Le stock n'est montré qu'à qui peut le voir (droit natif du module stock).
				'stock' => (isModEnabled('stock') && $this->user->hasRight('stock', 'lire') && (int) $p->type === 0)
					? price2num($p->stock_reel, 'MS') : null,
				'pertinence' => (int) $o->score.'/'.count($mots),
				'url' => DOL_URL_ROOT.'/product/card.php?id='.((int) $p->id),
			);
		}
		return $produits;
	}

	// ------------------------------------------------------------------ projet et devis

	/**
	 * Crée un projet pour le tiers, avec la référence donnée par le module de numérotation des projets.
	 * L'utilisateur en devient chef de projet, comme à la création depuis la fiche native.
	 *
	 * @param  int    $socid       Tiers
	 * @param  string $titre       Titre du projet (le besoin exprimé au téléphone)
	 * @param  string $description Description (résumé de la conversation), facultatif
	 * @return array               id, ref, titre, url
	 * @throws MmiCallAssistException
	 */
	public function creerProjet($socid, $titre, $description = '')
	{
		global $conf, $langs;
		$this->exigerDroit('projet', 'creer');
		require_once DOL_DOCUMENT_ROOT.'/projet/class/project.class.php';

		$soc = $this->tiers($socid);
		$titre = dol_trunc(trim((string) $titre), 255, 'right', 'UTF-8', 1);
		if ($titre === '') {
			throw new MmiCallAssistException($langs->trans('MMICallAssistTitleRequired'));
		}

		$projet = new Project($this->db);
		$projet->socid = $soc->id;
		$projet->title = $titre;
		$projet->description = (string) $description;
		$projet->date_c = dol_now();
		$projet->date_start = dol_now();
		$projet->public = 0;                                       // réservé aux contacts du projet
		$projet->statut = getDolGlobalInt('PROJECT_CREATE_NO_DRAFT') ? 1 : 0;
		$projet->usage_opportunity = 0;
		$projet->usage_task = 1;

		// Référence : même recherche du modèle de numérotation que Dolibarr (Project::createFromClone).
		$modele = getDolGlobalString('PROJECT_ADDON', 'mod_project_simple');
		foreach (array_merge(array('/'), (array) $conf->modules_parts['models']) as $reldir) {
			$fichier = dol_buildpath($reldir.'core/modules/project/'.$modele.'.php', 0);
			if (file_exists($fichier)) {
				dol_include_once($reldir.'core/modules/project/'.$modele.'.php');
				$numerotation = new $modele();
				$projet->ref = $numerotation->getNextValue($soc, $projet);
				break;
			}
		}
		if (empty($projet->ref) || (is_numeric($projet->ref) && $projet->ref <= 0)) {
			throw new MmiCallAssistException($langs->trans('MMICallAssistNoProjectNumbering'));
		}

		$this->db->begin();
		$id = $projet->create($this->user);
		if ($id <= 0) {
			$this->db->rollback();
			throw new MmiCallAssistException($projet->error ? $projet->error : implode(', ', $projet->errors));
		}
		$projet->add_contact($this->user->id, 'PROJECTLEADER', 'internal');
		$this->db->commit();

		return array('id' => (int) $id, 'ref' => (string) $projet->ref, 'titre' => $projet->title,
			'url' => DOL_URL_ROOT.'/projet/card.php?id='.((int) $id));
	}

	/**
	 * Crée un devis brouillon pour le tiers, rattaché au projet s'il y en a un. Conditions et mode de
	 * règlement, durée de validité : ceux du tiers et de la configuration, comme le formulaire natif.
	 *
	 * @param  int    $socid    Tiers
	 * @param  int    $projetid Projet (0 : aucun)
	 * @param  string $note     Note privée (résumé de l'appel), facultative
	 * @return array            Le devis (même forme que devis())
	 * @throws MmiCallAssistException
	 */
	public function creerDevis($socid, $projetid = 0, $note = '')
	{
		$this->exigerDroit('propal', 'creer');
		require_once DOL_DOCUMENT_ROOT.'/comm/propal/class/propal.class.php';

		$soc = $this->tiers($socid);
		$devis = new Propal($this->db);
		$devis->socid = $soc->id;
		$devis->fk_project = (int) $projetid;
		$devis->datep = dol_now();
		$devis->date = $devis->datep;
		$devis->duree_validite = getDolGlobalInt('PROPALE_VALIDITY_DURATION', 15);
		$devis->cond_reglement_id = (int) $soc->cond_reglement_id;
		$devis->mode_reglement_id = (int) $soc->mode_reglement_id;
		$devis->fk_account = (int) $soc->fk_account;
		$devis->note_private = (string) $note;
		$devis->origin = '';
		$devis->origin_id = 0;

		$id = $devis->create($this->user);
		if ($id <= 0) {
			throw new MmiCallAssistException($devis->error ? $devis->error : implode(', ', $devis->errors));
		}
		return $this->devis($id);
	}

	/**
	 * Un devis et ses lignes, pour l'affichage dans l'assistant.
	 *
	 * @param  int   $id Devis
	 * @return array     id, ref, socid, brouillon, total, lignes[], url
	 * @throws MmiCallAssistException
	 */
	public function devis($id)
	{
		global $langs;
		$this->exigerDroit('propal', 'lire');
		require_once DOL_DOCUMENT_ROOT.'/comm/propal/class/propal.class.php';

		$devis = new Propal($this->db);
		if ($devis->fetch((int) $id) <= 0) {
			throw new MmiCallAssistException($langs->trans('MMICallAssistUnknownQuote'));
		}
		$this->tiers($devis->socid);   // le devis d'un tiers invisible reste invisible

		$lignes = array();
		foreach ($devis->lines as $l) {
			$lignes[] = array(
				'ref' => (string) $l->product_ref,
				'libelle' => (string) ($l->product_label ? $l->product_label : dol_string_nohtmltag($l->desc)),
				'qte' => price2num($l->qty, 'MS'),
				'total_ht' => price($l->total_ht, 0, '', 1, -1, -1, 'auto'),
				'fk_product' => (int) $l->fk_product,
			);
		}
		return array(
			'id' => (int) $devis->id, 'ref' => (string) $devis->ref, 'socid' => (int) $devis->socid,
			'brouillon' => ((int) $devis->statut) === Propal::STATUS_DRAFT,
			'total_ht' => price($devis->total_ht, 0, '', 1, -1, -1, 'auto'),
			'total_ttc' => price($devis->total_ttc, 0, '', 1, -1, -1, 'auto'),
			'lignes' => $lignes,
			'url' => DOL_URL_ROOT.'/comm/propal/card.php?id='.((int) $devis->id),
		);
	}

	/**
	 * Ajoute un produit à un devis brouillon, au prix du client (niveau de prix, prix client, TVA par défaut),
	 * avec la description du produit, comme l'ajout depuis la fiche du devis.
	 *
	 * @param  int   $devisid   Devis (brouillon)
	 * @param  int   $productid Produit
	 * @param  float $qte       Quantité (> 0)
	 * @return array            Le devis à jour (même forme que devis())
	 * @throws MmiCallAssistException
	 */
	public function ajouterProduit($devisid, $productid, $qte)
	{
		global $langs, $mysoc;
		$this->exigerDroit('propal', 'creer');
		require_once DOL_DOCUMENT_ROOT.'/comm/propal/class/propal.class.php';

		$qte = (float) price2num($qte, 'MS');
		if ($qte <= 0) {
			throw new MmiCallAssistException($langs->trans('MMICallAssistBadQty'));
		}
		$devis = new Propal($this->db);
		if ($devis->fetch((int) $devisid) <= 0) {
			throw new MmiCallAssistException($langs->trans('MMICallAssistUnknownQuote'));
		}
		if ((int) $devis->statut !== Propal::STATUS_DRAFT) {
			// Un devis validé a été envoyé ou peut l'être : on ne le modifie pas dans son dos.
			throw new MmiCallAssistException($langs->trans('MMICallAssistQuoteNotDraft', $devis->ref));
		}
		$soc = $this->tiers($devis->socid);

		$p = new Product($this->db);
		if ($p->fetch((int) $productid) <= 0 || empty($p->status)) {
			throw new MmiCallAssistException($langs->trans('MMICallAssistUnknownProduct'));
		}

		$prix = $p->getSellPrice($mysoc, $soc);
		$tva = $prix['tva_tx'];
		$npr = !empty($prix['tva_npr']) ? 1 : 0;
		$lt1 = get_localtax($tva, 1, $soc, $mysoc, $npr);
		$lt2 = get_localtax($tva, 2, $soc, $mysoc, $npr);
		// Description du produit reprise sur la ligne, sauf si la configuration demande de ne pas le faire.
		$desc = getDolGlobalString('MAIN_PRODUCT_DISABLE_AUTOADD_DESC') ? '' : (string) $p->description;

		$r = $devis->addline(
			$desc, $prix['pu_ht'], $qte, $tva, $lt1, $lt2, $p->id, 0, $prix['price_base_type'], $prix['pu_ttc'],
			$npr, (int) $p->type, -1, 0, 0, 0, (float) $p->cost_price, '', '', '', array(), $p->fk_unit
		);
		if ($r <= 0) {
			throw new MmiCallAssistException($devis->error ? $devis->error : implode(', ', $devis->errors));
		}
		return $this->devis($devis->id);
	}
}
