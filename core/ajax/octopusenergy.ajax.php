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

try {
    require_once dirname(__FILE__) . '/../../../../core/php/core.inc.php';
    include_file('core', 'authentification', 'php');

    if (!isConnect('admin')) {
        throw new Exception(__('401 - Accès non autorisé', __FILE__));
    }

    ajax::init();

    if (init('action') === 'syncNow') {
        $eqLogic = octopusenergy::byId(init('id'));
        if (!is_object($eqLogic)) {
            throw new Exception(__('Équipement Octopus Energy introuvable : ', __FILE__) . init('id'));
        }
        // Force le renouvellement du token en cas de changement d'identifiants récent
        $eqLogic->setCache('fr_jwt_token', '');
        $eqLogic->setCache('fr_jwt_expiry', 0);
        $eqLogic->syncFullData();
        ajax::success();
    }

    throw new Exception(__('Aucune méthode correspondante à : ', __FILE__) . init('action'));
} catch (Exception $e) {
    ajax::error(displayException($e), $e->getCode());
}