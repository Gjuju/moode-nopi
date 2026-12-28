<?php
/*
 * SPDX-License-Identifier: GPL-3.0-or-later
 * Copyright 2026 The moOde audio player project / Tim Curtis
 * Copyright 2026 @Gjuju
*/

require_once __DIR__ . '/cdsp.php';
require_once __DIR__ . '/common.php';
require_once __DIR__ . '/peripheral.php';
require_once __DIR__ . '/sql.php';

// Equalizer curves run by CamillaDSP, stored in cfg_eq as JSON:
// {"gain": dB, "bands": [{"type": "Peaking", "freq": Hz, "q": Q, "gain": dB}, ...]}
class Eq {
	const CONFIG_FILE = '__equalizer__.yml';
	const BAND_TYPES = array('Peaking', 'Lowshelf', 'Highshelf', 'LowshelfFO', 'HighshelfFO', 'Tilt');
	const MAX_BANDS = 32;
	// The CamillaDSP config the Equalizer runs on top of ('off' when none)
	const BASE_PARAM = 'camilladsp_eq_base';
	const STEP_DESCRIPTION = 'moOde Equalizer';
	const FILTER_PREFIX = 'moode_eq_';

	private $dbh;

	function __construct($dbh) {
		$this->dbh = $dbh;
	}

	static function isActive() {
		return $_SESSION['camilladsp'] == self::CONFIG_FILE;
	}

	// The Equalizer is a CamillaDSP config: it needs CamillaDSP and excludes the other DSPs and configs
	static function ctlDisabled() {
		if ($_SESSION['multiroom_tx'] != 'Off' || $_SESSION['multiroom_rx'] == 'On') {
			return true;
		}
		if (self::isActive()) {
			return false;
		}
		return !CamillaDsp::isSupported() || allowDspInAlsaChain() == false || !self::wrappable($_SESSION['camilladsp']) ||
			$_SESSION['crossfeed'] != 'Off' || $_SESSION['eqfa12p'] != 'Off' || $_SESSION['alsaequal'] != 'Off';
	}

	// Configs the Equalizer can run on top of: Off, or a config of its own (not Custom, not Headbox's)
	private static function wrappable($config) {
		return !in_array($config, array('custom', 'headbox.yml', self::CONFIG_FILE));
	}

	// The config the Equalizer runs on top of, 'off' when none or when its file is gone
	static function getBase() {
		$base = $_SESSION[self::BASE_PARAM] ?? 'off';
		if ($base == 'off') {
			return 'off';
		}
		$cdsp = new CamillaDsp($base, $_SESSION['cardnum'], $_SESSION['camilladsp_quickconv']);
		if (basename($base) == $base && is_file($cdsp->getConfigsLocationsFileName() . $base)) {
			return $base;
		}
		workerLog('eq: CamillaDSP config ' . $base . ' not found, the Equalizer runs on its own');
		return 'off';
	}

	// What the header shows, the same for all sessions (curve_id 0: Equalizer off)
	function getHeaderState() {
		return array(
			'camilladsp' => $_SESSION['camilladsp'],
			'eq_base' => $_SESSION[self::BASE_PARAM] ?? 'off',
			'eq_curve_id' => self::isActive() ? intval($this->getActiveId()) : 0,
			'eq_available' => $_SESSION['camilladsp'] != 'off' && !self::ctlDisabled()
		);
	}

	// Why a config cannot be the base: '' when it can
	private function baseError($cdsp, $base) {
		if ($base == 'off') {
			return '';
		}
		if (!self::wrappable($base) || basename($base) != $base || !is_file($cdsp->getConfigsLocationsFileName() . $base)) {
			return 'it is not available.';
		}
		$ymlCfg = yaml_parse_file($cdsp->getConfigsLocationsFileName() . $base);
		if (($ymlCfg['devices']['capture']['channels'] ?? 0) != 2) {
			return 'it does not have 2 capture channels.';
		}
		if ($cdsp->checkConfigFile($base)['valid'] != CDSP_CHECK_VALID) {
			return 'it is not valid.';
		}
		return '';
	}

	// Turn the Equalizer on with a curve, on top of the active CamillaDSP config, or off with 0 (session open)
	// Returns false when refused
	function selectCurve($newCurve, $cdsp) {
		if ($newCurve == (self::isActive() ? $this->getActiveId() : 0)) {
			return true;
		}
		if ($newCurve != 0 && !isset($this->getCurves()[$newCurve])) {
			return false;
		}
		$currentMode = $_SESSION['camilladsp'];
		if ($newCurve == 0) {
			// Back to the config it ran on top of
			$newMode = self::getBase();
			phpSession('write', self::BASE_PARAM, 'off');
		} else {
			if (!self::isActive()) {
				$error = $this->baseError($cdsp, $currentMode);
				if ($error != '') {
					$_SESSION['notify']['title'] = NOTIFY_TITLE_ALERT;
					$_SESSION['notify']['msg'] = 'The Equalizer cannot run on top of this CamillaDSP config: ' . $error;
					return false;
				}
				phpSession('write', self::BASE_PARAM, $currentMode);
			}
			$this->setActive($newCurve);
			$this->writeConfig();
			$newMode = self::CONFIG_FILE;
		}
		phpSession('write', 'camilladsp', $newMode);
		$cdsp->activateConfig($newMode, $currentMode);
		return true;
	}

	// A CamillaDSP config chosen in Audio Config, the header menu or the REST API (session open): it
	// becomes the base when the Equalizer runs, Custom and Headbox turn the Equalizer off
	// Returns the new and current modes for CamillaDsp::activateConfig(), null when refused
	function selectCdspConfig($newMode, $cdsp) {
		$currentMode = $_SESSION['camilladsp'];
		if (!self::isActive()) {
			phpSession('write', 'camilladsp', $newMode);
			return array($newMode, $currentMode);
		}
		if (!self::wrappable($newMode)) {
			phpSession('write', self::BASE_PARAM, 'off');
			phpSession('write', 'camilladsp', $newMode);
			return array($newMode, $currentMode);
		}
		$error = $this->baseError($cdsp, $newMode);
		if ($error != '') {
			$_SESSION['notify']['title'] = NOTIFY_TITLE_ALERT;
			$_SESSION['notify']['msg'] = 'The Equalizer cannot run on top of this CamillaDSP config: ' . $error;
			return null;
		}
		phpSession('write', self::BASE_PARAM, $newMode);
		$this->writeConfig();
		return array(self::CONFIG_FILE, self::CONFIG_FILE);
	}

	// Generate the CamillaDSP config of a curve (the active one by default): the base config, or
	// the template with the moOde devices, with the Equalizer at the start of its pipeline
	function writeConfig($curve = null) {
		$base = self::getBase();
		$cdsp = new CamillaDsp(self::CONFIG_FILE, $_SESSION['cardnum'], $_SESSION['camilladsp_quickconv']);
		if ($base == 'off') {
			$cdsp->newConfig(self::CONFIG_FILE);
		} else {
			$cdsp->copyConfig($base, self::CONFIG_FILE);
		}
		$this->writeFilters($cdsp->getCurrentConfigFileName(), $curve ?? $this->getCurve($this->getActiveId()), $base == 'off');
		if ($base == 'off' || $_SESSION['cdsp_fix_playback'] == 'Yes') {
			$cdsp->setPlaybackDevice($_SESSION['cardnum'], $_SESSION['alsa_output_mode']);
		}
	}

	// Apply a curve being edited: keep the rest of the config, then reload it
	function previewConfig($cdsp, $curve) {
		$this->writeFilters($cdsp->getConfigsLocationsFileName() . self::CONFIG_FILE, $curve);
		$cdsp->reloadConfig();
	}

	// Replace the Equalizer filters and pipeline steps, or all of them for the template
	private function writeFilters($configFileName, $curve, $replaceAll = false) {
		$ymlCfg = yaml_parse_file($configFileName);
		$filters = $replaceAll ? array() : ($ymlCfg['filters'] ?? array());
		$pipeline = array();
		foreach ($replaceAll ? array() : ($ymlCfg['pipeline'] ?? array()) as $step) {
			if (($step['description'] ?? '') == self::STEP_DESCRIPTION) {
				foreach ($step['names'] ?? array() as $name) {
					unset($filters[$name]);
				}
			} else {
				$pipeline[] = $step;
			}
		}

		$eqFilters = array(self::FILTER_PREFIX . 'gain' => array('type' => 'Gain', 'parameters' => array('gain' => $curve['gain'] ?? 0)));
		foreach ($curve['bands'] ?? array() as $i => $band) {
			$eqFilters[self::FILTER_PREFIX . 'band_' . ($i + 1)] = self::filterConfig($band);
		}
		$names = array_keys($eqFilters);
		$ymlCfg['title'] = 'Equalizer';
		$ymlCfg['description'] = 'Equalizer curve: ' . ($curve['name'] ?? 'none');
		$ymlCfg['filters'] = $eqFilters + $filters;
		$ymlCfg['pipeline'] = array_merge(array(
			array('type' => 'Filter', 'description' => self::STEP_DESCRIPTION, 'channels' => array(0), 'names' => $names),
			array('type' => 'Filter', 'description' => self::STEP_DESCRIPTION, 'channels' => array(1), 'names' => $names)),
			$pipeline);
		$yaml = preg_replace('/^---\s*\R/', '', yaml_emit($ymlCfg));
		file_put_contents($configFileName, preg_replace('/\R\.\.\.\s*$/', "\n", $yaml));
	}

	// id => name
	function getCurves() {
		$curves = array();
		$result = sqlQuery('SELECT id, curve_name FROM cfg_eq ORDER BY id', $this->dbh);
		if (is_array($result)) {
			foreach ($result as $row) {
				$curves[$row['id']] = $row['curve_name'];
			}
		}
		return $curves;
	}

	function getCurve($id) {
		$result = sqlQuery('SELECT id, curve_name, settings FROM cfg_eq WHERE id=' . intval($id), $this->dbh);
		if (!is_array($result)) {
			return null;
		}
		$settings = $this->sanitize(json_decode($result[0]['settings'], true));
		return array('id' => $result[0]['id'], 'name' => $result[0]['curve_name'],
			'gain' => $settings['gain'], 'bands' => $settings['bands']);
	}

	function getActiveId() {
		$result = sqlQuery('SELECT id FROM cfg_eq WHERE active=1', $this->dbh);
		return is_array($result) ? intval($result[0]['id']) : 0;
	}

	function setActive($id) {
		sqlQuery('UPDATE cfg_eq SET active=0 WHERE active=1', $this->dbh);
		sqlQuery('UPDATE cfg_eq SET active=1 WHERE id=' . intval($id), $this->dbh);
	}

	function saveCurve($id, $settings) {
		$json = json_encode($this->sanitize($settings));
		sqlQuery("UPDATE cfg_eq SET settings='" . SQLite3::escapeString($json) . "' WHERE id=" . intval($id), $this->dbh);
	}

	function newCurve($name, $settings) {
		$json = json_encode($this->sanitize($settings));
		sqlQuery("INSERT INTO cfg_eq (curve_name, settings, active) VALUES ('" .
			SQLite3::escapeString($name) . "', '" . SQLite3::escapeString($json) . "', 0)", $this->dbh);
		$result = sqlQuery("SELECT max(id) AS id FROM cfg_eq", $this->dbh);
		return is_array($result) ? intval($result[0]['id']) : 0;
	}

	function removeCurve($id) {
		sqlQuery('DELETE FROM cfg_eq WHERE id=' . intval($id), $this->dbh);
	}

	// Backup (autocfg): a curve as text without quotes, "gain;type,freq,q,gain;..."
	function export() {
		$format = "eq_%s[%d] = \"%s\"\n";
		$str = '';
		$i = 0;
		foreach ($this->getCurves() as $id => $name) {
			$curve = $this->getCurve($id);
			$text = $curve['gain'];
			foreach ($curve['bands'] as $band) {
				$text .= ';' . implode(',', array($band['type'], $band['freq'], $band['q'], $band['gain']));
			}
			$str .= sprintf($format, 'curve_name', $i, $name);
			$str .= sprintf($format, 'curve_settings', $i, $text);
			$str .= sprintf($format, 'curve_active', $i, $id == $this->getActiveId() ? '1' : '0');
			$i++;
		}
		return $str;
	}

	// Restore (autocfg): replaces all the curves
	function import($values) {
		if (!is_array($values['eq_curve_name'] ?? null) || !is_array($values['eq_curve_settings'] ?? null)) {
			return;
		}
		sqlQuery('DELETE FROM cfg_eq', $this->dbh);
		foreach ($values['eq_curve_name'] as $i => $name) {
			$parts = explode(';', $values['eq_curve_settings'][$i]);
			$settings = array('gain' => array_shift($parts), 'bands' => array());
			foreach ($parts as $part) {
				$band = explode(',', $part);
				$settings['bands'][] = array('type' => $band[0], 'freq' => $band[1] ?? 1000, 'q' => $band[2] ?? 1, 'gain' => $band[3] ?? 0);
			}
			$id = $this->newCurve($name, $settings);
			if (($values['eq_curve_active'][$i] ?? '0') == '1') {
				$this->setActive($id);
			}
		}
	}

	// Keep only known band types and values within the page limits
	function sanitize($settings) {
		$clean = array('gain' => self::limit($settings['gain'] ?? 0, -48, 24, 0), 'bands' => array());
		$bands = is_array($settings['bands'] ?? null) ? array_slice($settings['bands'], 0, self::MAX_BANDS) : array();
		foreach ($bands as $band) {
			$type = in_array($band['type'] ?? '', self::BAND_TYPES) ? $band['type'] : 'Peaking';
			$clean['bands'][] = array('type' => $type, 'freq' => self::limit($band['freq'] ?? 1000, 10, 20000, 1000),
				'q' => self::limit($band['q'] ?? 1, 0.1, 10, 1), 'gain' => self::limit($band['gain'] ?? 0, -24, 24, 0));
		}
		return $clean;
	}

	private static function limit($value, $min, $max, $default) {
		$value = is_numeric($value) ? floatval($value) : $default;
		return is_finite($value) ? max($min, min($max, $value)) : $default;
	}

	// CamillaDSP filter of a band (Tilt is a BiquadCombo)
	static function filterConfig($band) {
		switch ($band['type']) {
			case 'Tilt':
				return array('type' => 'BiquadCombo', 'parameters' => array('type' => 'Tilt', 'gain' => $band['gain']));
			case 'LowshelfFO':
			case 'HighshelfFO':
				return array('type' => 'Biquad', 'parameters' => array('type' => $band['type'],
					'freq' => $band['freq'], 'gain' => $band['gain']));
			default:
				return array('type' => 'Biquad', 'parameters' => array('type' => $band['type'],
					'freq' => $band['freq'], 'q' => $band['q'], 'gain' => $band['gain']));
		}
	}
}
