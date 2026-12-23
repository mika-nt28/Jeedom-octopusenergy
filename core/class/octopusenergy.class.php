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
	public function toHtml($_version = 'dashboard') {
      $replace = $this->preToHtml($_version);
      if (!is_array($replace)) {
          return $replace;
      }
      $version = jeedom::versionAlias($_version);

      $cmdLogicalIds = [
          'balance', 'kitty_balance', 'last_bill_amount', 'last_bill_date',
          'current_rate', 'standing_charge', 'tariff_code', 'is_offpeak',
          'is_intelligent_dispatch', 'tempo_color_today', 'tempo_color_tomorrow',
          'index_total', 'index_hp', 'index_hc', 'conso_yesterday', 'conso_month',
          'eco_session_active', 'eco_session_name', 'eco_session_end'
      ];

      foreach ($cmdLogicalIds as $logicalId) {
          $cmd = $this->getCmd('info', $logicalId);
          if (is_object($cmd)) {
              $replace['#' . $logicalId . '#'] = $cmd->execCmd();
              $replace['#' . $logicalId . '_id#'] = $cmd->getId();
              $replace['#' . $logicalId . '_unite#'] = $cmd->getUnite();
              $replace['#' . $logicalId . '_visible#'] = ($cmd->getIsVisible() == 1) ? '' : 'display:none;';
          } else {
              $replace['#' . $logicalId . '#'] = '-';
              $replace['#' . $logicalId . '_id#'] = '';
              $replace['#' . $logicalId . '_unite#'] = '';
              $replace['#' . $logicalId . '_visible#'] = 'display:none;';
          }
      }

      $refresh = $this->getCmd('action', 'refresh');
      if (is_object($refresh)) {
          $replace['#refresh_id#'] = $refresh->getId();
      }

      return $this->postToHtml($_version, template_replace($replace, getTemplate('core', $version, 'octopusenergy', 'octopusenergy')));
  }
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
			['logicalId' => 'refresh', 'name' => 'Rafraîchir', 'type' => 'action', 'subType' => 'other', 'unite' => '', 'historized' => 0],
		  
			// Eco-session
			['logicalId' => 'eco_session_active', 'name' => 'Éco-session en cours', 'type' => 'info', 'subType' => 'binary', 'unite' => '', 'historized' => 0],
			['logicalId' => 'eco_session_name', 'name' => 'Nom de Éco-session', 'type' => 'info', 'subType' => 'string', 'unite' => '', 'historized' => 0],
			['logicalId' => 'eco_session_end',	'name' => 'Prochaine Éco-session (Fin)', 'type' => 'info', 'subType' => 'string', 'unite' => '', 'historized' => 0]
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

		// 1. Si aucun numéro de compte n'est renseigné, on récupère le premier compte lié à l'utilisateur
		if (empty($accountNumber)) {
			$viewerQuery = json_encode([
				'query' => 'query { viewer { accounts { number } } }'
			]);
			$viewerRes = $this->callGraphQL($viewerQuery, $token);
			if (isset($viewerRes['data']['viewer']['accounts'][0]['number'])) {
				$accountNumber = $viewerRes['data']['viewer']['accounts'][0]['number'];
				$this->setConfiguration('account_number', $accountNumber);
				$this->save(true);
			} else {
				throw new Exception('Aucun numéro de compte trouvé sur cet espace client.');
			}
		}

		// 2. Récupération des comptes, soldes, cagnotte et propriétés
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

		$data = $this->callGraphQL($query, $token);
		if (!isset($data['data']['account'])) {
			throw new Exception('Impossible de lire les données du compte ' . $accountNumber);
		}
		$account = $data['data']['account'];

		// 3. Synchronisation Solde, Cagnotte & Propriétés (en passant directement $account si possible pour éviter un appel)
		$propertyId = $this->syncFranceAccountAndFinance($accountNumber, $token, $account);
		$this->syncFranceCurrentTariff($accountNumber, $token);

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
	  
		// 8. Synchronisation des Eco-sessions
		$this->syncFranceEcoSessions($accountNumber, $token);
	}
	private function syncFranceLastBill($accountNumber, $token) {
		$query = json_encode([
			'query' => 'query getLastBill($accountNumber: String!) {
				account(accountNumber: $accountNumber) {
					bills(first: 5) {
						edges {
							node {
								__typename
								id
								issuedDate
								... on FraBillingDocumentType {
									totalCharges {
										grossTotal
										netTotal
									}
								}
								... on InvoiceType {
									totalCharges {
										grossTotal
									}
								}
								... on PeriodBasedDocumentType {
									totalCharges {
										grossTotal
									}
								}
								... on StatementType {
									totalCharges {
										grossTotal
									}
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

		// Si une erreur subsiste, on interroge automatiquement le schéma Kraken pour connaître les vrais champs
		if (isset($res['errors'])) {
			$schemaQuery = json_encode([
				'query' => '{ __type(name: "FraBillingDocumentType") { fields { name type { name kind ofType { name } } } } }'
			]);
			$schemaRes = $this->callGraphQL($schemaQuery, $token);
			log::add('octopusenergy', 'error', 'Champs réels FraBillingDocumentType : ' . json_encode($schemaRes));
			return;
		}

		$edges = $res['data']['account']['bills']['edges'] ?? [];
		if (empty($edges)) {
			return;
		}

		// Tri par date d'émission décroissante pour garantir d'avoir la DERNIÈRE facture
		usort($edges, function($a, $b) {
			$dateA = strtotime($a['node']['issuedDate'] ?? '1970-01-01');
			$dateB = strtotime($b['node']['issuedDate'] ?? '1970-01-01');
			return $dateB <=> $dateA;
		});

		$lastBill = $edges[0]['node'] ?? null;

		if ($lastBill) {
			$rawAmount = $lastBill['totalCharges']['grossTotal'] ?? null;

			if ($rawAmount !== null) {
				$amountEuros = is_int($rawAmount) ? round($rawAmount / 100, 2) : round((float)$rawAmount, 2);
				$this->checkAndUpdateCmd('last_bill_amount', $amountEuros);
			}

			if (!empty($lastBill['issuedDate'])) {
				$this->checkAndUpdateCmd('last_bill_date', date('d/m/Y', strtotime($lastBill['issuedDate'])));
			}
		}
	}
	private function syncFranceAccountAndFinance($accountNumber, $token) {
		// Fenêtre des 7 derniers jours au format ISO 8601 pour garantir de capter le dernier index Enedis
		$startAt = gmdate('Y-m-d\T00:00:00\Z', strtotime('-7 days'));
		$endAt = gmdate('Y-m-d\T23:59:59\Z');

		$query = json_encode([
			'query' => 'query getAccountDetails($accountNumber: String!, $startAt: DateTime!, $endAt: DateTime!) {
				account(accountNumber: $accountNumber) {
					balanceDetails {
						amount
					}
					ledgers {
						balance
						ledgerType
					}
					bills(first: 5) {
						edges {
							node {
								__typename
								issuedDate
								... on FraBillingDocumentType {
									totalCharges { grossTotal }
								}
								... on InvoiceType {
									totalCharges { grossTotal }
								}
								... on PeriodBasedDocumentType {
									totalCharges { grossTotal }
								}
								... on StatementType {
									totalCharges { grossTotal }
								}
							}
						}
					}
					agreements(first: 5) {
						edges {
							node {
								isActive
								validFrom
								validTo
								product {
									code
									displayName
								}
								supplyPoint {
									readings(startAt: $startAt, endAt: $endAt, readingType: ACCUMULATION) {
										importReadings(last: 1) {
											edges {
												node {
													value
													units
													intervalEnd
												}
											}
										}
									}
								}
								energySupplyRate {
									standingRate {
										pricePerUnit
										pricePerUnitWithTaxes
										unitType
									}
									consumptionRates(first: 10) {
										edges {
											node {
												pricePerUnit
												pricePerUnitWithTaxes
												unitType
												validFrom
												validTo
											}
										}
									}
								}
							}
						}
					}
					properties {
						id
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
		$account = $res['data']['account'] ?? null;

		if (!$account) {
			log::add('octopusenergy', 'error', 'Erreur récupération compte : ' . json_encode($res));
			return '';
		}

		// 1. Solde du compte & Cagnotte (ledgers)
		$electricityBalance = null;
		if (isset($account['ledgers']) && is_array($account['ledgers'])) {
			foreach ($account['ledgers'] as $ledger) {
				if (strpos($ledger['ledgerType'], 'POT') !== false) {
					$this->checkAndUpdateCmd('kitty_balance', round($ledger['balance'] / 100, 2));
				} elseif ($ledger['ledgerType'] === 'FRA_ELECTRICITY_LEDGER' && $ledger['balance'] != 0) {
					$electricityBalance = round($ledger['balance'] / 100, 2);
				}
			}
		}

		if ($electricityBalance !== null) {
			$this->checkAndUpdateCmd('balance', $electricityBalance);
		} elseif (isset($account['balanceDetails']['amount'])) {
			$rawBalance = $account['balanceDetails']['amount'];
			$balanceEuros = is_numeric($rawBalance) ? round((float)$rawBalance / 100, 2) : 0;
			$this->checkAndUpdateCmd('balance', $balanceEuros);
		}

		// 2. Dernière facture (triée par date décroissante)
		$edges = $account['bills']['edges'] ?? [];
		if (!empty($edges)) {
			usort($edges, function($a, $b) {
				$dateA = strtotime($a['node']['issuedDate'] ?? '1970-01-01');
				$dateB = strtotime($b['node']['issuedDate'] ?? '1970-01-01');
				return $dateB <=> $dateA;
			});

			$lastBill = $edges[0]['node'] ?? null;
			if ($lastBill) {
				if (isset($lastBill['totalCharges']['grossTotal'])) {
					$rawAmount = $lastBill['totalCharges']['grossTotal'];
					$amountEuros = is_int($rawAmount) ? round($rawAmount / 100, 2) : round((float)$rawAmount, 2);
					$this->checkAndUpdateCmd('last_bill_amount', $amountEuros);
				}
				if (!empty($lastBill['issuedDate'])) {
					$this->checkAndUpdateCmd('last_bill_date', date('d/m/Y', strtotime($lastBill['issuedDate'])));
				}
			}
		}

		// 3. Contrat actif, Code tarifaire, Abonnement journalier, Tarif kWh et Index total
		$agreementEdges = $account['agreements']['edges'] ?? [];
		$activeAgreement = null;

		foreach ($agreementEdges as $edge) {
			$agr = $edge['node'] ?? [];
			if (!empty($agr['isActive'])) {
				$activeAgreement = $agr;
				break;
			}
		}
		if (!$activeAgreement && !empty($agreementEdges)) {
			$lastEdge = end($agreementEdges);
			$activeAgreement = $lastEdge['node'] ?? null;
		}

		$apiRateFound = false;
		if ($activeAgreement) {
			// Code tarifaire (ex: INTELLIGENT_OCTOPUS)
			$tariffCode = $activeAgreement['product']['code'] ?? ($activeAgreement['product']['displayName'] ?? '');
			if ($tariffCode !== '') {
				$this->checkAndUpdateCmd('tariff_code', $tariffCode);
			}

// Index du compteur via supplyPoint -> readings -> importReadings
$readingEdges = $activeAgreement['supplyPoint']['readings']['importReadings']['edges'] ?? [];
log::add('octopusenergy', 'debug', 'Relevés bruts Enedis : ' . json_encode($readingEdges));

if (!empty($readingEdges)) {
	// On cherche la date (intervalEnd) la plus récente
	$latestDate = '';
	foreach ($readingEdges as $edge) {
		$d = $edge['node']['intervalEnd'] ?? '';
		if ($d > $latestDate) {
			$latestDate = $d;
		}
	}

	$indexTotal = 0;
	foreach ($readingEdges as $edge) {
		$node = $edge['node'] ?? [];
		if (($node['intervalEnd'] ?? '') !== $latestDate) {
			continue; // On ne garde que les relevés du dernier jour connu
		}

		$val = (float)($node['value'] ?? 0);
		$units = strtoupper($node['units'] ?? '');
		if ($units === 'WH' || $val > 1000000) {
			$val = $val / 1000;
		}

		$register = strtoupper($node['register'] ?? '');
		if (strpos($register, 'HP') !== false || strpos($register, 'PEAK') !== false) {
			$this->checkAndUpdateCmd('index_hp', round($val, 2));
		} elseif (strpos($register, 'HC') !== false || strpos($register, 'OFF_PEAK') !== false) {
			$this->checkAndUpdateCmd('index_hc', round($val, 2));
		}

		$indexTotal += $val;
	}

	if ($indexTotal > 0) {
		// Correction du logicalId : 'index_total' au lieu de 'total_index'
		$this->checkAndUpdateCmd('index_total', round($indexTotal, 2));
	}
}


			$supplyRate = $activeAgreement['energySupplyRate'] ?? null;
			if ($supplyRate) {
				// Abonnement journalier TTC (YEARS_ON_SUPPLY_PER_DIEM = centimes/an -> divisé par 100 puis par 365)
				$standing = $supplyRate['standingRate']['pricePerUnitWithTaxes'] ?? ($supplyRate['standingRate']['pricePerUnit'] ?? null);
				$standingUnit = $supplyRate['standingRate']['unitType'] ?? '';
				if ($standing !== null) {
					$standingVal = (float)$standing / 100;
					if (strpos($standingUnit, 'YEAR') !== false || $standingVal > 10) {
						$standingVal = $standingVal / 365;
					}
					$this->checkAndUpdateCmd('standing_charge', round($standingVal, 4));
				}

				// Tarif du kWh TTC (centimes/kWh -> divisé par 100)
				$rateEdges = $supplyRate['consumptionRates']['edges'] ?? [];
				if (!empty($rateEdges)) {
					$selectedRate = $rateEdges[0]['node'] ?? null;
					if ($selectedRate) {
						$rawUnit = $selectedRate['pricePerUnitWithTaxes'] ?? ($selectedRate['pricePerUnit'] ?? 0);
						$unitVal = round((float)$rawUnit / 100, 4);

						if ($unitVal > 0) {
							$this->checkAndUpdateCmd('current_rate', $unitVal);
							$apiRateFound = true;
						}
					}
				}
			}
		}

		// Repli sur le tarif manuel si l'API ne renvoie pas de tarif
		if (!$apiRateFound) {
			$kwhPrice = (float)str_replace(',', '.', config::byKey('kwhPrice', 'octopusenergy', 0));
			if ($kwhPrice > 0) {
				$this->checkAndUpdateCmd('current_rate', $kwhPrice);
			}
		}

		return $account['properties'][0]['id'] ?? '';
	}
	private function syncFranceCurrentTariff($accountNumber, $token) {
		// 1. Introspection de SupplyPointInterface pour voir les types de compteurs France et leurs champs
		$introspectQuery = json_encode([
			'query' => '{
				__type(name: "SupplyPointInterface") {
					possibleTypes {
						name
						fields {
							name
							type {
								name
								kind
								ofType { name kind ofType { name } }
							}
						}
					}
				}
			}'
		]);

		$schemaRes = $this->callGraphQL($introspectQuery, $token);
		$possibleTypes = $schemaRes['data']['__type']['possibleTypes'] ?? [];
		foreach ($possibleTypes as $pt) {
			$fNames = array_column($pt['fields'] ?? [], 'name');
			log::add('octopusenergy', 'debug', 'Type SupplyPoint [' . $pt['name'] . '] => champs : ' . implode(', ', $fNames));
		}

		// 2. Récupération des points de livraison avec pagination (first: 10)
		$query = json_encode([
			'query' => 'query getSupplyPoints($accountNumber: String!) {
				account(accountNumber: $accountNumber) {
					properties {
						supplyPointsInterface(first: 10) {
							edges {
								node {
									__typename
									id
								}
							}
						}
					}
				}
			}',
			'variables' => ['accountNumber' => $accountNumber]
		]);

		$res = $this->callGraphQL($query, $token);
		log::add('octopusenergy', 'debug', 'Retour supplyPointsInterface : ' . json_encode($res));
	}
	private function syncFranceEcoSessions($accountNumber, $token) {
		$query = json_encode([
			'query' => 'query getFraCampaignsAndPot($accountNumber: String!) {
				account(accountNumber: $accountNumber) {
					campaigns {
						slug
						name
						startDate
						expiryDate
					}
					fraPotLedger {
						name
						currentBalanceDetails {
							amount
							currency
						}
					}
				}
			}',
			'variables' => ['accountNumber' => $accountNumber]
		]);

		$response = $this->callGraphQL($query, $token);

		if (!isset($response['data']['account'])) {
			log::add('octopusenergy', 'debug', 'Aucune donnée account retournée : ' . json_encode($response));
			return;
		}

		$accountData = $response['data']['account'];
		$today = date('Y-m-d');
		$isEnrolled = 0;
		$campaignName = 'Aucune';
		$campaignEnd = 'Aucune';

		// 1. Vérifier si le compte est inscrit à une campagne Éco-session active
		if (!empty($accountData['campaigns'])) {
			foreach ($accountData['campaigns'] as $campaign) {
				if (strpos($campaign['slug'], 'eco_session') !== false) {
					$startOk = empty($campaign['startDate']) || $campaign['startDate'] <= $today;
					$endOk = empty($campaign['expiryDate']) || $campaign['expiryDate'] >= $today;

					if ($startOk && $endOk) {
						$isEnrolled = 1;
						$campaignName = $campaign['name'];
						$campaignEnd = !empty($campaign['expiryDate']) ? date('d/m/Y', strtotime($campaign['expiryDate'])) : 'Illimitée';
						break;
					}
				}
			}
		}

		// 2. Récupérer le solde de la cagnotte Octopus Energy France (montant renvoyé en centimes)
		$potAmount = 0;
		if (isset($accountData['fraPotLedger']['currentBalanceDetails']['amount'])) {
			$potAmount = round((float)$accountData['fraPotLedger']['currentBalanceDetails']['amount'] / 100, 2);
		}

		// 3. Mise à jour des commandes Jeedom
		$this->checkAndUpdateCmd('eco_session_active', $isEnrolled);
		$this->checkAndUpdateCmd('eco_session_name', $campaignName);
		$this->checkAndUpdateCmd('eco_session_end', $campaignEnd);
		$this->checkAndUpdateCmd('kitty_balance', $potAmount);
	}
	/* Utilitaire de conversion (Kraken renvoie parfois en centimes TTC, parfois en euros décimaux) */
	private function formatKrakenPrice($rawPrice) {
		$val = (float)$rawPrice;
		// Si la valeur est > 1 (ex: 20.65 centimes), on divise par 100 pour avoir 0.2065 €/kWh
		return ($val > 1) ? round($val / 100, 4) : round($val, 4);
	}
	private function syncFranceIntelligentDispatch($accountNumber, $token) {
		// 1. On vérifie d'abord si un appareil (borne/véhicule) est rattaché au compte
		$checkQuery = json_encode([
			'query' => 'query checkDevices($accountNumber: String!) {
				devices(accountNumber: $accountNumber) {
					id
				}
			}',
			'variables' => ['accountNumber' => $accountNumber]
		]);
		
		$checkRes = $this->callGraphQL($checkQuery, $token);
		$devices = $checkRes['data']['devices'] ?? [];

		// Si aucun appareil n'est trouvé, on arrête proprement sans appeler plannedDispatches
		if (empty($devices)) {
			$this->checkAndUpdateCmd('is_intelligent_dispatch', 0);
			return;
		}

		// 2. Un appareil existe : on peut interroger plannedDispatches sans risque d'erreur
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