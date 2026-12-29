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
 * along with Jeedom. If not, see <http://www.gnu.org/licenses/>.
 */

require_once dirname(__FILE__) . '/../../../core/php/core.inc.php';

function temperature_install()
{
    //Config CRON
    config::save('functionality::cron5::enable', 0, 'temperature');
    config::save('functionality::cron10::enable', 0, 'temperature');
    config::save('functionality::cron15::enable', 0, 'temperature');
    config::save('functionality::cron30::enable', 1, 'temperature');
    config::save('functionality::cronhourly::enable', 0, 'temperature');

    $cron = cron::byClassAndFunction('temperature', 'pull');
    if (is_object($cron)) {
        $cron->remove();
    }

    //message::add('Plugin Température', 'Merci pour l\'installation du plugin.');
}

function temperature_update()
{
    // Pas de clé API (aucune API plugin exposée) : purge d'une éventuelle clé héritée
    temperature_removeApiKey();

    $cron = cron::byClassAndFunction('temperature', 'pull');
    if (is_object($cron)) {
        $cron->remove();
    }

    if (config::byKey('functionality::cron5::enable', 'temperature', -1) == -1) {
        config::save('functionality::cron5::enable', 0, 'temperature');
    }

    if (config::byKey('functionality::cron10::enable', 'temperature', -1) == -1) {
        config::save('functionality::cron10::enable', 0, 'temperature');
    }

    if (config::byKey('functionality::cron15::enable', 'temperature', -1) == -1) {
        config::save('functionality::cron15::enable', 0, 'temperature');
    }

    if (config::byKey('functionality::cron30::enable', 'temperature', -1) == -1) {
        config::save('functionality::cron30::enable', 1, 'temperature');
    }

    if (config::byKey('functionality::cronHourly::enable', 'temperature', -1) == -1) {
        config::save('functionality::cronHourly::enable', 0, 'temperature');
    }

    temperature_removeOldFiles();

    $plugin = plugin::byId('temperature');
    $eqLogics = eqLogic::byType($plugin->getId());
    log::add('temperature', 'debug', '│ :fg-warning:' . (__('Étape', __FILE__)) . ' 1/3 :/fg:───▶︎ ' . (__('Mise en place des nouveautés', __FILE__)));
    foreach ($eqLogics as $eqLogic) {
        //temperature_updateLogicalId($eqLogic, 'alert_1',null,null);
        temperature_updateLogicalId($eqLogic, 'IndiceChaleur', 'heat_index', 1);
        temperature_updateLogicalId($eqLogic, 'alerte_humidex', 'alert_2', null);
        temperature_updateLogicalId($eqLogic, 'info_inconfort', 'td', null);
        temperature_updateLogicalId($eqLogic, 'palerte_humidex', 'alert_1', null);
        temperature_updateLogicalId($eqLogic, 'heat_index', 'humidex', 0, 'Indice de Chaleur (Humidex)', 'DELETE'); // Modification du 7/12/2020
        temperature_updateLogicalId($eqLogic, 'windchill', null, 1, 'Température ressentie'); // Modification du 7/12/2020
        temperature_updateLogicalId($eqLogic, 'td', null, null, 'Message'); // Modification du 7/12/2020
        temperature_updateLogicalId($eqLogic, 'td_num', null, null, 'Message numérique'); // Modification du 7/12/2020
        // Ancien réglage "vent" renommé "wind" (même nom que dans le plugin rosee)
        if ($eqLogic->getConfiguration('vent', '') != '') {
            $eqLogic->setConfiguration('wind', $eqLogic->getConfiguration('vent'));
            $eqLogic->setConfiguration('vent', null);
            $eqLogic->save(true);
            log::add('temperature', 'debug', '│ ───▶︎ ' . $eqLogic->getHumanName() . ' : ' . __('Réglage vent renommé wind', __FILE__));
        }
        // Recopie des mesures (case "Recopier les données des paramètres dans les commandes") : conservée pour les équipements qui ont déjà ces commandes, désactivée pour les autres
        if ($eqLogic->getConfiguration('copySourceCmd', '') === '') {
            $copy = 0;
            foreach (array('temperature', 'humidityrel', 'wind') as $logicalId) {
                if (is_object($eqLogic->getCmd('info', $logicalId))) {
                    $copy = 1;
                    break;
                }
            }
            $eqLogic->setConfiguration('copySourceCmd', $copy);
            $eqLogic->save(true);
            log::add('temperature', 'debug', '│ ───▶︎ ' . $eqLogic->getHumanName() . ' : ' . __('Recopie des mesures', __FILE__) . ' = ' . $copy);
        }
    }
    log::add('temperature', 'debug', '│ :fg-warning:' . (__('Étape', __FILE__)) . ' 2/3 :/fg:───▶︎ ' . (__('Suppression des commandes obsolètes', __FILE__)));
    log::add('temperature', 'debug', '│ :fg-warning:' . (__('Étape', __FILE__)) . ' 3/3 :/fg:───▶︎ ' . (__('Sauvegarde des équipements', __FILE__)));
    // Sauvegarde complète (postSave) : nouvelles commandes créées puis valeurs mises à jour pour les équipements actifs
    // Erreur d'un équipement (configuration incomplète) déjà ajoutée au log par le plugin : la mise à jour continue avec les suivants
    temperature_removeConstantCalcul();
    temperature_fixCmdNames();
    foreach (eqLogic::byType('temperature') as $eq) {
        try {
            $eq->save();
        } catch (Throwable $e) {
        }
    }

    // Sécurité : si une clé API subsiste malgré la purge, la désactiver et la restreindre
    temperature_disableApiKey();
}

// Fonctions préfixées par l'id du plugin : pas de conflit avec les mêmes fonctions d'un autre plugin chargées dans le même processus PHP
function temperature_updateLogicalId($eqLogic, $from, $to, $_historizeRound = null, $name = null, $unite = null)
{
    $command = $eqLogic->getCmd(null, $from);
    if (is_object($command)) {
        if ($to != null) {
            $command->setLogicalId($to);
        }
        if ($_historizeRound != null) {
            log::add('temperature', 'debug', '[INFO] ' . __('Correction de l\'arrondi (nombre de décimales) pour', __FILE__) . ' : ' . $from . ' ->  ' . __('Par la valeur', __FILE__) . ' : ' . $_historizeRound);
            $command->setConfiguration('historizeRound', $_historizeRound);
        }
        if ($name != null) {
            $command->setName($name);
        }
        if ($unite != null) {
            if ($unite == 'DELETE') {
                $unite = null;
            }
            $command->setUnite($unite);
        }
        $command->save(true);
    }
}
// Fichiers des anciennes versions supprimés à la mise à jour (la mise à jour du plugin ne retire pas les fichiers absents de la nouvelle version)
function temperature_removeOldFiles()
{
    $oldFiles = array(
        // Fichier de présentation du dépôt GitHub, inutile dans Jeedom
        'README.md',
        // Traduction française inutile (le français est la langue des sources)
        'core/i18n/fr_FR.json',
    );
    $root = dirname(__FILE__) . '/../';
    foreach ($oldFiles as $oldFile) {
        if (!file_exists($root . $oldFile)) {
            continue;
        }
        unlink($root . $oldFile);
        log::add('temperature', 'debug', '| :fg-info:───▶︎ ' . __('Suppression du fichier', __FILE__) . ' ::/fg: ' . $oldFile);
    }
}

function temperature_remove()
{
    $cron = cron::byClassAndFunction('temperature', 'pull');
    if (is_object($cron)) {
        $cron->remove();
    }
    // Suppression Clef API
    temperature_removeApiKey();
}

// Correction du 27/12/2026 : formule de calcul réduite à un nombre (ex. "360", reste d'anciennes versions de la création des commandes) : la commande valait toujours ce nombre ; formule supprimée
// Seul un nombre seul est supprimé : une formule de l'utilisateur (avec #value#, une autre commande ou une fonction) est conservée
function temperature_removeConstantCalcul()
{
    foreach (eqLogic::byType('temperature') as $eqLogic) {
        foreach ($eqLogic->getCmd('info') as $cmd) {
            $calcul = trim((string) $cmd->getConfiguration('calculValueOffset', ''));
            if ($calcul !== '' && is_numeric($calcul)) {
                $cmd->setConfiguration('calculValueOffset', '');
                $cmd->save(true);
                log::add('temperature', 'debug', '│ ───▶︎ ' . $eqLogic->getHumanName() . ' : ' . $cmd->getName() . ' : ' . __('formule de calcul incorrecte supprimée', __FILE__) . ' (' . $calcul . ')');
            }
        }
    }
}

// Noms de commandes corrigés (fautes d'orthographe) : la commande garde son id, ses scénarios et son historique
// Commande renommée seulement si elle porte encore l'ancien nom : un nom choisi par l'utilisateur est conservé
function temperature_fixCmdNames()
{
    $names = array(
        'Pré Alerte Humidex' => 'Préalerte Humidex',
    );
    foreach (eqLogic::byType('temperature') as $eqLogic) {
        foreach ($eqLogic->getCmd() as $cmd) {
            if (!isset($names[$cmd->getName()])) continue;
            $old = $cmd->getName();
            $new = $names[$old];
            if (is_object(cmd::byEqLogicIdCmdName($eqLogic->getId(), $new))) continue;
            try {
                $cmd->setName($new);
                $cmd->save(true);
                log::add('temperature', 'debug', '│ ───▶︎ ' . $eqLogic->getHumanName() . ' : ' . __('Nom de commande corrigé', __FILE__) . ' : ' . $old . ' ───▶︎ ' . $new);
            } catch (Exception $e) {
                log::add('temperature', 'debug', '│ ───▶︎ ' . $eqLogic->getHumanName() . ' : ' . __('Nom de commande non corrigé', __FILE__) . ' : ' . $old . ' (' . $e->getMessage() . ')');
            }
        }
    }
}

// Purge d'une éventuelle clé API héritée (aucune API plugin exposée) : appelée au début de update et dans remove
function temperature_removeApiKey()
{
    $pluginId = basename(realpath(__DIR__ . '/..'));
    config::remove('api', $pluginId);
    config::remove("api::{$pluginId}::mode");
    config::remove("api::{$pluginId}::restricted");
}

// Sécurité : si une clé API subsiste malgré la purge, la désactiver et la restreindre
function temperature_disableApiKey()
{
    $pluginId = basename(realpath(__DIR__ . '/..'));
    if (config::byKey('api', $pluginId) !== '') {
        config::save("api::{$pluginId}::mode", 'disable');
        config::save("api::{$pluginId}::restricted", 1);
    }
}
