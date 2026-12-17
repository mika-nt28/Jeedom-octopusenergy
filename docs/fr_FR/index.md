# Documentation du plugin Octopus Energy

## Description

Ce plugin permet de connecter votre installation domotique **Jeedom** à votre compte **Octopus Energy** (France et Royaume-Uni) via l'API officielle Kraken. Il permet de suivre vos consommations électriques, vos tarifs en cours, votre solde financier, les jours Tempo ainsi que les créneaux de pilotage **Intelligent Octopus**.

---

## Configuration du plugin

Après installation et activation du plugin depuis le Market Jeedom ou via GitHub, aucune configuration globale spécifique n'est requise sur la page de gestion du plugin.

---

## Configuration des équipements

La configuration des équipements Octopus Energy est accessible depuis le menu : **Plugins → Énergie → Octopus Energy**.

Cliquez sur **Ajouter** pour créer un nouvel équipement, puis renseignez les paramètres suivants dans l'onglet **Équipement** :

* **Nom de l'équipement** : nom affiché sur votre dashboard Jeedom.
* **Objet parent** : objet auquel rattacher l'équipement.
* **Catégorie** : choisissez de préférence *Énergie*.
* **Activer / Visible** : cochez ces deux cases pour activer la collecte des données et afficher la tuile sur le dashboard.
* **Pays** : sélectionnez **France** (ou **UK** selon l'origine de votre contrat).
* **Identifiant / Email** : adresse e-mail de connexion à votre espace client Octopus Energy.
* **Mot de passe / Clé API** : mot de passe de votre espace client (utilisé pour obtenir le jeton d'authentification sécurisé) ou clé API selon le pays sélectionné.
* **Numéro de compte** *(optionnel)* : votre numéro de compte au format `A-XXXXXXXX`. Si vous laissez ce champ vide, le plugin le récupérera et l'enregistrera automatiquement lors de la première synchronisation.

> **Note :** Cliquez sur **Sauvegarder** pour déclencher la création automatique des commandes et lancer la première récupération des données.

---

## Commandes

Une fois l'équipement sauvegardé, les commandes suivantes sont disponibles :

### Commandes Actions
* **Rafraîchir** : force une synchronisation immédiate de toutes les données auprès des serveurs Octopus Energy.

### Commandes Informations
* **Solde** *(numérique, €)* : solde financier actuel de votre compte client.
* **Cagnotte** *(numérique, €)* : montant cumulé sur votre cagnotte Octopus Energy.
* **Dernière facture** *(numérique, €)* : montant TTC de la dernière facture émise.
* **Tarif actuel** *(numérique, €/kWh)* : prix du kWh TTC en vigueur sur le créneau horaire actuel.
* **Période tarifaire** *(autre)* : indique le créneau en cours (`HP` pour Heures Pleines, `HC` pour Heures Creuses, etc.).
* **Couleur Tempo Aujourd'hui** *(autre)* : couleur du jour Tempo (`Bleu`, `Blanc`, `Rouge`).
* **Couleur Tempo Demain** *(autre)* : couleur Tempo du lendemain (mise à jour dès publication officielle).
* **Consommation** *(numérique, kWh)* : relevé de consommation électrique associé à votre point de livraison.
* **Créneau Intelligent Actif** *(binaire)* : passe à `1` lorsqu'un créneau de recharge **Intelligent Octopus** est actif, et `0` en dehors des plages pilotées.

---

## Utilisation dans les scénarios

Vous pouvez utiliser la commande **Créneau Intelligent Actif** comme déclencheur dans vos scénarios Jeedom afin d'optimiser automatiquement vos gros consommateurs (chauffe-eau, recharge véhicule, chauffage) pendant les plages pilotées par Octopus Energy.

---

## Dépannage (FAQ)

* **Les commandes restent vides après la sauvegarde :**
  * Vérifiez l'exactitude de votre adresse e-mail et de votre mot de passe dans la configuration de l'équipement.
  * Passez le niveau de log du plugin sur **Debug** (**Analyse → Logs**), cliquez sur **Rafraîchir** sur votre équipement et vérifiez les messages retournés dans le log `octopusenergy`.
* **Message `Unable to find device for given account` dans les logs Debug :**
  * Ce message apparaît uniquement lorsque votre compte ne possède pas de borne ou de véhicule enregistré sur l'offre *Intelligent Octopus*. Il est purement informatif et n'affecte pas la remontée des autres données.