<?php
/*
 * SPDX-License-Identifier: GPL-3.0-or-later
 * Copyright 2026 The moOde audio player project / Tim Curtis
 * Copyright 2026 @Gjuju
*/

require_once __DIR__ . '/inc/common.php';
require_once __DIR__ . '/inc/cdsp.php';
require_once __DIR__ . '/inc/eq.php';
require_once __DIR__ . '/inc/session.php';
require_once __DIR__ . '/inc/sql.php';

$dbh = sqlConnect();
phpSession('open');

// CSRF token
$_csrf_token = htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES);
if (!empty($_POST)) {
	chkCsrfToken($_POST['csrf_token']);
}

chkVariables($_POST);

$eq = new Eq($dbh);
$canSwitch = !Eq::ctlDisabled();
if (isset($_POST['update_eq']) && $canSwitch) {
	$cdsp = new CamillaDsp($_SESSION['camilladsp'], $_SESSION['cardnum'], $_SESSION['camilladsp_quickconv']);
	$eq->selectCurve(intval($_POST['eq']), $cdsp);
	unset($cdsp);
}

// The curve shown: the one in use while the Equalizer is on, else the one being edited or the last one used
$curves = $eq->getCurves();
if (Eq::isActive()) {
	$curveId = $eq->getActiveId();
} else if (isset($_POST['curve_id']) && isset($curves[intval($_POST['curve_id'])])) {
	$curveId = intval($_POST['curve_id']);
} else if (isset($_GET['curve']) && isset($curves[intval($_GET['curve'])])) {
	$curveId = intval($_GET['curve']);
} else {
	$curveId = $eq->getActiveId() ?: array_key_first($curves);
}
$isActiveCurve = Eq::isActive() && $curveId == $eq->getActiveId();

$postedSettings = isset($_POST['curve_settings']) ? json_decode($_POST['curve_settings'], true) : null;

if (isset($_POST['save']) && $_POST['save'] == '1' && is_array($postedSettings)) {
	$eq->saveCurve($curveId, $postedSettings);
	if ($isActiveCurve) {
		$cdsp = new CamillaDsp($_SESSION['camilladsp'], $_SESSION['cardnum'], $_SESSION['camilladsp_quickconv']);
		$cdsp->activateConfig(Eq::CONFIG_FILE, Eq::CONFIG_FILE);
		unset($cdsp);
	}
	$_SESSION['notify']['title'] = NOTIFY_TITLE_INFO;
	$_SESSION['notify']['msg'] = 'Curve saved.';
} else if (isset($_POST['new_curve']) || isset($_POST['clone_curve'])) {
	$newName = trim($_POST['new_curve_name']);
	if (!preg_match('/^[A-Za-z0-9 .\-]{1,32}$/', $newName) || in_array($newName, $curves)) {
		$_SESSION['notify']['title'] = NOTIFY_TITLE_ALERT;
		$_SESSION['notify']['msg'] = 'This name is already used or not valid.';
	} else {
		if (isset($_POST['clone_curve']) && is_array($postedSettings)) {
			$settings = $postedSettings;
		} else {
			$settings = array('gain' => 0, 'bands' => array());
			foreach (array(31, 63, 125, 250, 500, 1000, 2000, 4000, 8000, 16000) as $freq) {
				$settings['bands'][] = array('type' => 'Peaking', 'freq' => $freq, 'q' => 1.41, 'gain' => 0);
			}
		}
		$curveId = $eq->newCurve($newName, $settings);
		// Keep editing the new curve, and hear it when the Equalizer is on
		if (Eq::isActive()) {
			$cdsp = new CamillaDsp($_SESSION['camilladsp'], $_SESSION['cardnum'], $_SESSION['camilladsp_quickconv']);
			$eq->selectCurve($curveId, $cdsp);
			unset($cdsp);
		} else {
			$eq->setActive($curveId);
		}
		$_SESSION['notify']['title'] = NOTIFY_TITLE_INFO;
		$_SESSION['notify']['msg'] = 'Curve created.';
	}
} else if (isset($_POST['remove_curve']) && $_POST['remove_curve'] == '1') {
	if (!$isActiveCurve && count($curves) > 1) {
		$eq->removeCurve($curveId);
		$curveId = $eq->getActiveId() ?: array_key_first($eq->getCurves());
		$_SESSION['notify']['title'] = NOTIFY_TITLE_INFO;
		$_SESSION['notify']['msg'] = 'Curve removed.';
	}
}

phpSession('close');

$curves = $eq->getCurves();
$curve = $eq->getCurve($curveId);
$isActiveCurve = Eq::isActive() && $curveId == $eq->getActiveId();

// Like Audio Config, the list turns the Equalizer on with a curve or off; when it cannot be turned on it only picks the curve to edit
$curveList = $canSwitch ? array(0 => 'Off') + $curves : $curves;
$curveSelected = $canSwitch && !Eq::isActive() ? 0 : $curveId;
foreach ($curveList as $id => $name) {
	$selected = ($id == $curveSelected) ? 'selected' : '';
	$_select['curve'] .= sprintf("<option value=\"%s\" %s>%s</option>\n", $id, $selected, htmlspecialchars($name, ENT_QUOTES));
}
$_curve_switch = $canSwitch ? '1' : '0';
$_curve_id = $curveId;
$_curve_name = htmlspecialchars($curve['name'], ENT_QUOTES);
$_curve_settings = htmlspecialchars(json_encode(array('gain' => $curve['gain'], 'bands' => $curve['bands'])), ENT_QUOTES);
$_curve_live = $isActiveCurve ? '1' : '0';
if ($isActiveCurve) {
	$_live_msg = 'The Equalizer is on with this curve: changes are heard while playing. Save keeps them, Revert goes back to the saved curve.';
} else if ($canSwitch) {
	$_live_msg = 'The Equalizer is off. Editing ' . $_curve_name . ': pick a curve in the list to turn the Equalizer on and hear it.';
} else {
	$_live_msg = 'The Equalizer cannot be turned on while another DSP or CamillaDSP config is in use (see Audio Config). Curves can be edited, not heard.';
}
$_disable_remove = ($isActiveCurve || count($curves) < 2) ? 'disabled' : '';
$_disable_remove_msg = $isActiveCurve ? 'Turn the Equalizer off to remove the curve it uses.' : '';
foreach (Eq::BAND_TYPES as $type) {
	$_select['band_type'] .= sprintf("<option value=\"%s\">%s</option>\n", $type, $type);
}

waitWorker('eq-config');

$tpl = "eq-config.html";
$section = basename(__FILE__, '.php');
storeBackLink($section, $tpl);

include('header.php');
eval("echoTemplate(\"" . getTemplate("templates/$tpl") . "\");");
include('footer.php');
