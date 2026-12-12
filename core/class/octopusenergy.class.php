<?php
/* This file is part of Jeedom.
*
* Jeedom is free software: you can redistribute it and/or modify
* it under the terms of the GNU General Public License as published by
* the Free Software Foundation, either version 3 of the License, or
* (at your option) any later version.
*
* Jeedom is distributed in the hope that it will be useful,
* but WITHOUT ANY WARRANTY; without even the implied warranty of
* MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
* GNU General Public License for more details.
*
* You should have received a copy of the GNU General Public License
* along with Jeedom. If not, see <http://gnu.org>.
*/

require_once __DIR__ . '/../../../../core/php/core.inc.php';

class octopusenergy extends eqLogic {
   
	const API_FR_GRAPHQL = 'https://api.oefr-kraken.energy/v1/graphql/';
	const API_UK_REST	= 'https://octopus.energy';

	/*	 * ************************* Méthodes statiques Jeedom *************************** */

	/**
	 * Exécuté toutes les 15 minutes : vérifie les créneaux dynamiques et bascules HP/HC
	 */
	public static function cron15() {
		foreach (self::byType('octopusenergy', true) as $eqLogic) {
			try {
				$eqLogic->syncFastData();
			} catch (Exception $e) {
				log::add('octopusenergy', 'error', '[' . $eqLogic->getHumanName() . '] Erreur cron15 : ' . $e->getMessage());
			}
		}
	}

	/**
	 * Exécuté toutes les heures (interroge les relevés lourds toutes les 4h pour respecter les rate-limits)
	 */
	public static function cronHourly() {
		$currentHour = (int)date('G');
		if ($currentHour % 4 !== 0) {
			return;
		}
		foreach (self::byType('octopusenergy', true) as $eqLogic) {
			try {
				$eqLogic->syncFullData();
			} catch (Exception $e) {
				log::add('octopusenergy', 'error', '[' . $eqLogic->getHumanName() . '] Erreur cronHourly : ' . $e->getMessage());
			}
		}
	}

	/*	 * ************************* Cycle de vie de l'équipement *************************** */

	public function preSave() {
		// Chiffrement automatique des secrets avant stockage en BDD
		$password = $this->getConfiguration('password');
		if ($password !== '' && strpos($password, 'enc:') !== 0) {
			$this->setConfiguration('password', 'enc:' . utils::encrypt($password));
		}
		$apiKey = $this->getConfiguration('api_key');
		if ($apiKey !== '' && strpos($apiKey, 'enc:') !== 0) {
			$this->setConfiguration('api_key', 'enc:' . utils::encrypt($apiKey));
		}
	}

	public function postSave() {
		$this->createDefaultCommands();
	}

	public function getDecryptedSecret($key) {
		$val = $this->getConfiguration($key);
		if (strpos($val, 'enc:') === 0) {
			return utils::decrypt(substr($val, 4));
		}
		return $val;
	}

	/*	 * ************************* Création des commandes Jeedom *************************** */

	public function createDefaultCommands() {
		$country = $this->getConfiguration('country', 'FR');
		$currency = ($country === 'UK') ? '£' : '€';
		$unitPrice = ($country === 'UK') ? 'p/kWh' : '€/kWh';

		$commands = [
			// Financier
			['logicalId' => 'balance', 'name' => 'Solde compte', 'type' => 'info', 'subType' => 'numeric', 'unite' => $currency, 'historized' => 1],
			['logicalId' => 'kitty_balance', 'name' => 'Cagnotte', 'type' => 'info', 'subType' => 'numeric', 'unite' => $currency, 'historized' => 1],
			['logicalId' => 'last_bill_amount', 'name' => 'Montant dernière facture', 'type' => 'info', 'subType' => 'numeric', 'unite' => $currency, 'historized' => 0],
			['logicalId' => 'last_bill_date', 'name' => 'Date dernière facture', 'type' => 'info', 'subType' => 'string', 'unite' => '', 'historized' => 0],

			// Tarifs & Créneaux
			['logicalId' => 'current_rate', 'name' => 'Tarif actuel kWh', 'type' => 'info', 'subType' => 'numeric', 'unite' => $unitPrice, 'historized' => 1],
			['logicalId' => 'standing_charge', 'name' => 'Abonnement journalier', 'type' => 'info', 'subType' => 'numeric', 'unite' => $currency, 'historized' => 0],
			['logicalId' => 'tariff_code', 'name' => 'Code tarifaire', 'type' => 'info', 'subType' => 'string', 'unite' => '', 'historized' => 0],
			['logicalId' => 'is_offpeak', 'name' => 'Heures Creuses en cours', 'type' => 'info', 'subType' => 'binary', 'unite' => '', 'historized' => 1],
			['logicalId' => 'is_intelligent_dispatch', 'name' => 'Créneau Intelligent actif', 'type' => 'info', 'subType' => 'binary', 'unite' => '', 'historized' => 1],
			['logicalId' => 'tempo_color_today', 'name' => 'Couleur jour (Tempo)', 'type' => 'info', 'subType' => 'string', 'unite' => '', 'historized' => 0],
			['logicalId' => 'tempo_color_tomorrow', 'name' => 'Couleur lendemain (Tempo)', 'type' => 'info', 'subType' => 'string', 'unite' => '', 'historized' => 0],

			// Consommation & Index
			['logicalId' => 'index_total', 'name' => 'Index total', 'type' => 'info', 'subType' => 'numeric', 'unite' => 'kWh', 'historized' => 1],
			['logicalId' => 'index_hp', 'name' => 'Index Heures Pleines', 'type' => 'info', 'subType' => 'numeric', 'unite' => 'kWh', 'historized' => 1],
			['logicalId' => 'index_hc', 'name' => 'Index Heures Creuses', 'type' => 'info', 'subType' => 'numeric', 'unite' => 'kWh', 'historized' => 1],
			['logicalId' => 'conso_yesterday', 'name' => 'Consommation veille', 'type' => 'info', 'subType' => 'numeric', 'unite' => 'kWh', 'historized' => 1],
			['logicalId' => 'conso_month', 'name' => 'Consommation mois en cours', 'type' => 'info', 'subType' => 'numeric', 'unite' => 'kWh', 'historized' => 1],

			// Action
			['logicalId' => 'refresh', 'name' => 'Rafraîchir', 'type' => 'action', 'subType' => 'other', 'unite' => '', 'historized' => 0]
		];

		$order = 1;
		foreach ($commands as $cmdConfig) {
			$cmd = $this->getCmd(null, $cmdConfig['logicalId']);
			if (!is_object($cmd)) {
				$cmd = new octopusenergyCmd();
				$cmd->setLogicalId($cmdConfig['logicalId']);
				$cmd->setEqLogic_id($this->getId());
				$cmd->setName($cmdConfig['name']);
				$cmd->setIsVisible(1);
				$cmd->setOrder($order++);
			}
			$cmd->setType($cmdConfig['type']);
			$cmd->setSubType($cmdConfig['subType']);
			$cmd->setUnite($cmdConfig['unite']);
			if ($cmdConfig['type'] === 'info') {
				$cmd->setIsHistorized($cmdConfig['historized']);
			}
			$cmd->save();
		}
	}
	/*	 * ************************* Synchronisation des données *************************** */

	public function syncFastData() {
		$country = $this->getConfiguration('country', 'FR');
		if ($country === 'FR') {
			$this->syncFranceData(false);
		} else {
			$this->syncUkData(false);
		}
	}

	public function syncFullData() {
		$country = $this->getConfiguration('country', 'FR');
		if ($country === 'FR') {
			$this->syncFranceData(true);
		} else {
			$this->syncUkData(true);
		}
	}

	/*	 * ************************* Pilote FRANCE (API GraphQL Kraken) *************************** */

	private function getFranceToken($forceRefresh = false) {
		log::add('octopusenergy','debug','Demande de Token');
		$token = $this->getCache('fr_jwt_token', '');
		$expiry = (int)$this->getCache('fr_jwt_expiry', 0);

		if (!$forceRefresh && $token !== '' && $expiry > (time() + 120)) {
			return $token;
		}

		$email = $this->getConfiguration('email');
		$password = $this->getDecryptedSecret('password');
		if ($email === '' || $password === '') {
			throw new Exception('Identifiants Octopus Energy France manquants.');
		}
		$query = json_encode([
			'query' => 'mutation ObtainKrakenToken($input: ObtainJSONWebTokenInput!) { obtainKrakenToken(input: $input) { token } }',
			'variables' => [
				'input' => [
					'email' => $email,
					'password' => $password
				]
			]
		]);

		$response = $this->callGraphQL($query);
		if (!isset($response['data']['obtainKrakenToken']['token'])) {
			throw new Exception('Échec authentification GraphQL Octopus France.');
		}

		$newToken = $response['data']['obtainKrakenToken']['token'];
		$this->setCache('fr_jwt_token', $newToken);
		$this->setCache('fr_jwt_expiry', time() + 3300); // Validité standard 1h (marge 5 min)

		return $newToken;
	}

	private function syncFranceData($fullSync = true) {
		$token = $this->getFranceToken();
		$accountNumber = $this->getConfiguration('account_number');

		// 1. Récupération des comptes, soldes, cagnotte et accords tarifaires
		$query = json_encode([
			'query' => 'query getAccount($accountNumber: String!) { 
				account(accountNumber: $accountNumber) { 
					status 
					balance 
					ledgers { balance ledgerType } 
					properties { id }
				} 
			}',
			'variables' => ['accountNumber' => $accountNumber]
		]);

		// Si aucun numéro de compte n'est renseigné, on récupère le premier compte lié à l'utilisateur
		if ($accountNumber === '') {
			$viewerRes = $this->callGraphQL(json_encode('query { viewer { accounts { number } } }'), $token);
			if (isset($viewerRes['data']['viewer']['accounts'][0]['number'])) {
				$accountNumber = $viewerRes['data']['viewer']['accounts'][0]['number'];
				$this->setConfiguration('account_number', $accountNumber);
				$this->save(true);
			} else {
			throw new Exception('Aucun numéro de compte trouvé sur cet espace client.');
			}
		}
		$data = $this->callGraphQL($query, $token);
		if (!isset($data['data']['account'])) {
			throw new Exception('Impossible de lire les données du compte ' . $accountNumber);
		}
		$account = $data['data']['account'];
		// 3. Synchronisation Solde, Cagnotte & Propriétés
		$propertyId = $this->syncFranceAccountAndFinance($accountNumber, $token);

		// 4. Synchronisation Dernière Facture (isolée pour ne pas bloquer le solde)
		$this->syncFranceLastBill($accountNumber, $token);

		// 5. Synchronisation Consommations
		if (!empty($propertyId)) {
			$this->syncFranceConsumption($accountNumber, $propertyId, $token);
		}

		// 6. Synchronisation Intelligent Octopus (créneaux actifs)
		$this->syncFranceIntelligentDispatch($accountNumber, $token);

		// 7. Synchronisation Couleurs Tempo & Créneaux HC
		$this->syncFranceTempoAndSchedule();
	}
	private function syncFranceLastBill($accountNumber, $token) {
		$query = json_encode([
			'query' => 'query getLastBill($accountNumber: String!) {
				account(accountNumber: $accountNumber) {
					bills(first: 1) {
						edges {
							node {
								__typename
								issuedDate
								... on FraBillingDocumentType {
									totalGrossAmount
								}
								... on InvoiceType {
									grossAmount
								}
								... on StatementType {
									amount
								}
							}
						}
					}
				}
			}',
			'variables' => ['accountNumber' => $accountNumber]
		]);

		$res = $this->callGraphQL($query, $token);
		log::add('octopusenergy', 'debug', 'Retour bills : ' . json_encode($res));

		$lastBill = $res['data']['account']['bills']['edges'][0]['node'] ?? null;

		if ($lastBill) {
			// Récupération du montant selon le type de document retourné
			$rawAmount = $lastBill['totalGrossAmount'] 
				?? $lastBill['grossAmount'] 
				?? $lastBill['amount'] 
				?? null;

			if ($rawAmount !== null) {
				$this->checkAndUpdateCmd('last_bill_amount', round((float)$rawAmount / 100, 2));
			}

			if (!empty($lastBill['issuedDate'])) {
				$this->checkAndUpdateCmd('last_bill_date', date('d/m/Y', strtotime($lastBill['issuedDate'])));
			}
		}
	}
  	private function syncFranceAccountAndFinance($accountNumber, $token) {
		$query = json_encode([
			'query' => 'query getAccountDetails($accountNumber: String!) {
				account(accountNumber: $accountNumber) {
					balance
					ledgers { balance ledgerType }
					bills(first: 1) {
						edges {
							node {
								totalCharges { grossAmount }
								issuedDate
							}
						}
					}
					properties { id }
				}
			}',
			'variables' => ['accountNumber' => $accountNumber]
		]);

		$res = $this->callGraphQL($query, $token);
		$account = $res['data']['account'] ?? null;

		if (!$account) {
			log::add('octopusenergy', 'error', 'Erreur récupération compte : ' . json_encode($res));
			return '';
		}

		// Solde compte
		if (isset($account['balance'])) {
			$this->checkAndUpdateCmd('balance', round($account['balance'] / 100, 2));
		}

		// Cagnotte (kitty_balance)
		if (isset($account['ledgers']) && is_array($account['ledgers'])) {
			foreach ($account['ledgers'] as $ledger) {
				if (strpos($ledger['ledgerType'], 'POT') !== false) {
					$this->checkAndUpdateCmd('kitty_balance', round($ledger['balance'] / 100, 2));
				}
			}
		}

		// Dernière facture
		$lastBill = $account['bills']['edges'][0]['node'] ?? null;
		if ($lastBill) {
			if (isset($lastBill['totalCharges']['grossAmount'])) {
				$this->checkAndUpdateCmd('last_bill_amount', round($lastBill['totalCharges']['grossAmount'] / 100, 2));
			}
			if (!empty($lastBill['issuedDate'])) {
				$this->checkAndUpdateCmd('last_bill_date', date('d/m/Y', strtotime($lastBill['issuedDate'])));
			}
		}

		// Tarif configuré manuellement par défaut (si l'API ne renvoie pas la grille tarifaire)
		$kwhPrice = (float)str_replace(',', '.', config::byKey('kwhPrice', 'octopusenergy', 0));
		if ($kwhPrice > 0) {
			$this->checkAndUpdateCmd('current_rate', $kwhPrice);
		}

		return $account['properties'][0]['id'] ?? '';
	}
	private function syncFranceIntelligentDispatch($accountNumber, $token) {
		$query = json_encode([
			'query' => 'query getDispatches($accountNumber: String!) {
				plannedDispatches(accountNumber: $accountNumber) {
					startDt
				endDt
				}
			}',
			'variables' => ['accountNumber' => $accountNumber]
		]);
		$res = $this->callGraphQL($query, $token);
		$dispatches = $res['data']['plannedDispatches'] ?? [];
		$now = time();
		$isActive = 0;
		foreach ($dispatches as $slot) {
			$start = strtotime($slot['startDt']);
			$end = strtotime($slot['endDt']);
			if ($now >= $start && $now <= $end) {
				$isActive = 1;
				break;
			}
		}
		$this->checkAndUpdateCmd('is_intelligent_dispatch', $isActive);
	}
	private function syncFranceConsumption($accountNumber, $propertyId, $token) {
		log::add('octopusenergy', 'debug', 'syncFranceConsumption');
		if (empty($propertyId)) {
			log::add('octopusenergy', 'warning', 'Aucun propertyId trouvé pour la consommation.');
			return;
		}

		$startAt = date('Y-m-01\T00:00:00\Z');
		$endAt = date('Y-m-d\T23:59:59\Z');

		$query = json_encode([
			'query' => 'query getFullAccount($accountNumber: String!, $startAt: DateTime!, $endAt: DateTime!) { 
				account(accountNumber: $accountNumber) { 
					properties {
						id
						measurements(
							first: 35,
							utilityFilters: [{ electricityFilters: { readingFrequencyType: DAY_INTERVAL, readingDirection: CONSUMPTION } }],
							startAt: $startAt,
							endAt: $endAt
						) {
							edges {
								node {
									readAt
									value
									unit
								}
							}
						}
					}
				} 
			}',
			'variables' => [
				'accountNumber' => $accountNumber,
				'startAt' => $startAt,
				'endAt' => $endAt
			]
		]);

		$res = $this->callGraphQL($query, $token);

		if (isset($res['data']['account']['properties'][0]['measurements']['edges'])) {
			$edges = $res['data']['account']['properties'][0]['measurements']['edges'];

			if (!empty($edges)) {
				$monthTotalKwh = 0;
				$lastDayKwh = 0;

				foreach ($edges as $edge) {
					$node = $edge['node'];
					$val = (float)($node['value'] ?? 0);

					// Conversion en kWh si l'API renvoie des Wh
					if (isset($node['unit']) && strtoupper($node['unit']) === 'WH') {
						$val = $val / 1000;
					}

					$monthTotalKwh += $val;
					$lastDayKwh = $val;
				}

				// Calcul du coût estimé selon le tarif configuré
				$kwhPrice = (float)str_replace(',', '.', config::byKey('kwhPrice', 'octopusenergy', 0.2516));
				$lastDayCost = $lastDayKwh * $kwhPrice;

				$this->checkAndUpdateCmd('conso_yesterday', round($lastDayKwh, 3));
				$this->checkAndUpdateCmd('cost_yesterday', round($lastDayCost, 2));
				$this->checkAndUpdateCmd('conso_month', round($monthTotalKwh, 3));

				log::add('octopusenergy', 'debug', "Conso mise à jour : Veille = {$lastDayKwh} kWh ({$lastDayCost} €), Mois = {$monthTotalKwh} kWh");
			} else {
				log::add('octopusenergy', 'debug', 'Aucune mesure retournée dans edges.');
			}
		} else {
			log::add('octopusenergy', 'error', 'Erreur structure réponse GraphQL : ' . json_encode($res));
		}
	}
	private function syncFranceTempoAndSchedule() {
		// 1. Calcul Heures Creuses (par défaut 22h00 - 06h00)
		$hour = (int)date('G');
		$isOffpeak = ($hour >= 22 || $hour < 6) ? 1 : 0;
		$this->checkAndUpdateCmd('is_offpeak', $isOffpeak);
		// 2. Récupération couleurs EDF Tempo (Aujourd'hui et Demain)
		$colors = [1 => 'Bleu', 2 => 'Blanc', 3 => 'Rouge'];
		$todayJson = @file_get_contents('api-couleur-tempo.fr');
		if ($todayJson) {
			$todayData = json_decode($todayJson, true);
			$code = $todayData['codeJour'] ?? 0;
			$this->checkAndUpdateCmd('tempo_color_today', $colors[$code] ?? 'Inconnu');
		}
		$tomorrowJson = @file_get_contents('api-couleur-tempo.fr');
		if ($tomorrowJson) {
			$tomorrowData = json_decode($tomorrowJson, true);
			$code = $tomorrowData['codeJour'] ?? 0;
			$this->checkAndUpdateCmd('tempo_color_tomorrow', $colors[$code] ?? 'Non connu');
		}
	}
/*	 * ************************* Pilote UK (API REST Octopus Energy) *************************** */
	private function syncUkData($fullSync = true) {
		$apiKey = $this->getDecryptedSecret('api_key');
		$accountNumber = $this->getConfiguration('account_number');
		$mpan = $this->getConfiguration('meter_id');
		$serial = $this->getConfiguration('meter_serial');
		if ($apiKey === '' || $accountNumber === '') {
			throw new Exception('Clé API ou numéro de compte UK manquant.');
		}
		// 1. Infos compte (solde et contrat actif)
		$accountData = $this->callRestUK('accounts/' . $accountNumber . '/', $apiKey);
		if (isset($accountData['balance'])) {
			$this->checkAndUpdateCmd('balance', round($accountData['balance'] / 100, 2));
		}
		// Extraction du tarif Agile / Tracker / Go actuel si renseigné
		$productCode = $this->getConfiguration('uk_product_code');
		$tariffCode = $this->getConfiguration('uk_tariff_code');
		if ($productCode !== '' && $tariffCode !== '') {
			$nowIso = gmdate('Y-m-d\TH:i:00\Z');
			$nextIso = gmdate('Y-m-d\TH:i:00\Z', time() + 1800);
			$endpoint = "products/{$productCode}/electricity-tariffs/{$tariffCode}/standard-unit-rates/?period_from={$nowIso}&period_to={$nextIso}";
			$rateData = $this->callRestUK($endpoint, $apiKey);
			if (isset($rateData['results'][0]['value_inc_vat'])) {
				$currentRate = (float)$rateData['results'][0]['value_inc_vat'];
				$this->checkAndUpdateCmd('current_rate', round($currentRate, 2));
				$this->checkAndUpdateCmd('is_offpeak', ($currentRate < 15.0) ? 1 : 0);
			}
		} else {
			$this->evaluateOffPeakSchedule();
		}
		// 2. Consommation veille (si MPAN et Serial configurés)
		if ($fullSync && $mpan !== '' && $serial !== '') {
			$from = gmdate('Y-m-d\T00:00:00\Z', strtotime('-1 day'));
			$to   = gmdate('Y-m-d\T23:59:59\Z', strtotime('-1 day'));
			$consoEndpoint = "electricity-meter-points/{$mpan}/meters/{$serial}/consumption/?period_from={$from}&period_to={$to}&group_by=day";
			$consoData = $this->callRestUK($consoEndpoint, $apiKey);
			if (isset($consoData['results'][0]['consumption'])) {
				$this->checkAndUpdateCmd('conso_yesterday', round((float)$consoData['results'][0]['consumption'], 3));
			}
		}
	}
	/*	 * ************************* Utilitaires Métier & Réseau *************************** */
	private function evaluateOffPeakSchedule() {
		$schedule = trim($this->getConfiguration('offpeak_hours', ''));
		if ($schedule === '') {
			return;
		}
		$nowMinutes = ((int)date('H') * 60) + (int)date('i');
		$isOffPeak = 0;
		// Supporte plusieurs plages séparées par virgule : ex "22:00-06:00,12:30-14:30"
		$ranges = explode(',', $schedule);
		foreach ($ranges as $range) {
			$parts = explode('-', trim($range));
			if (count($parts) !== 2) {
				continue;
			}
			list($startH, $startM) = array_map('intval', explode(':', $parts[0]));
			list($endH, $endM)	 = array_map('intval', explode(':', $parts[1]));
			$startTotal = ($startH * 60) + $startM;
			$endTotal   = ($endH * 60) + $endM;
			if ($startTotal < $endTotal) {
				if ($nowMinutes >= $startTotal && $nowMinutes < $endTotal) {
					$isOffPeak = 1;
				}
			} else {
				// Plage à cheval sur minuit (ex: 22:00 - 06:00)
				if ($nowMinutes >= $startTotal || $nowMinutes < $endTotal) {
					$isOffPeak = 1;
				}
			}
		}
		$this->checkAndUpdateCmd('is_offpeak', $isOffPeak);
		$hpPrice = (float)$this->getConfiguration('price_hp', 0);
		$hcPrice = (float)$this->getConfiguration('price_hc', 0);
		if ($hpPrice > 0) {
			$this->checkAndUpdateCmd('current_rate', ($isOffPeak === 1 && $hcPrice > 0) ? $hcPrice : $hpPrice);
		}
	}
	private function callGraphQL($payload, $token = '') {
		log::add('octopusenergy','debug','Connexion a GraphQL =>'.$payload);
		$timeout = (int)config::byKey('api_timeout', 'octopusenergy', 15);
		$ch = curl_init(self::API_FR_GRAPHQL);
		$headers = [
			'Content-Type: application/json',
			'Accept: application/json',
			'User-Agent: Jeedom-OctopusEnergy/1.0'
		];
		if ($token !== '') {
			$headers[] = 'Authorization: JWT ' . $token;
		}
		curl_setopt_array($ch, [
			CURLOPT_IPRESOLVE	  => CURL_IPRESOLVE_V4,
			//CURLOPT_DNS_SERVERS	=> '1.1.1.1,8.8.8.8',
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_POST		   => true,
			CURLOPT_POSTFIELDS	 => $payload,
			CURLOPT_HTTPHEADER	 => $headers,
			CURLOPT_TIMEOUT		=> $timeout
		]);

		$response = curl_exec($ch);
		$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$curlErr  = curl_error($ch);
		curl_close($ch);
		if ($curlErr !== '') {
			throw new Exception('Erreur cURL GraphQL : ' . $curlErr);
		}
		log::add('octopusenergy','debug','Connexion a GraphQL $response='.$response);
		$decoded = json_decode($response, true);
		if ($httpCode >= 400 || isset($decoded['errors'])) {
			$msg = isset($decoded['errors'][0]['message']) ? $decoded['errors'][0]['message'] : 'HTTP ' . $httpCode;
			throw new Exception('API Octopus France : ' . $msg);
		}
		return $decoded;
	}
	private function callRestUK($endpoint, $apiKey) {
		$timeout = (int)config::byKey('api_timeout', 'octopusenergy', 15);
		$ch = curl_init(self::API_UK_REST . ltrim($endpoint, '/'));
		curl_setopt_array($ch, [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_USERPWD		=> $apiKey . ':',
			CURLOPT_TIMEOUT		=> $timeout
		]);
		$response = curl_exec($ch);
		$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$curlErr  = curl_error($ch);
		curl_close($ch);
		if ($curlErr !== '') {
			throw new Exception('Erreur cURL REST UK : ' . $curlErr);
		}
		if ($httpCode >= 400) {
			throw new Exception('API Octopus UK HTTP ' . $httpCode);
		}
		return json_decode($response, true);
	}
}
class octopusenergyCmd extends cmd {
	public function execute($_options = array()) {
		$eqLogic = $this->getEqLogic();
		if ($this->getLogicalId() === 'refresh') {
			$eqLogic->syncFullData();
		}
	}
}