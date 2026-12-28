<?php
/*
 * SPDX-License-Identifier: GPL-3.0-or-later
 * Copyright 2014 The moOde audio player project / Tim Curtis
*/

require_once __DIR__ . '/../inc/common.php';
require_once __DIR__ . '/../inc/session.php';
require_once __DIR__ . '/../inc/cdsp.php';
require_once __DIR__ . '/../inc/eq.php';
require_once __DIR__ . '/../inc/mpd.php';

chkVariables($_GET);
chkVariables($_POST);

switch ($_GET['cmd']) {
	case 'cdsp_set_config':
		if (isset($_POST['cdspconfig']) && !empty($_POST['cdspconfig'])) {
			phpSession('open');
			$cdsp = new CamillaDsp($_SESSION['camilladsp'], $_SESSION['cardnum'], $_SESSION['camilladsp_quickconv']);
			$modes = (new Eq(sqlConnect()))->selectCdspConfig($_POST['cdspconfig'], $cdsp);
			phpSession('close');

			if ($modes) {
				$cdsp->activateConfig($modes[0], $modes[1]);
			} else {
				http_response_code(400);
			}
			unset($cdsp);
		} else {
			sendFECmd('cdsp_config_update_failed');
			workerLog('camilla.php: Error: $_POST[cdspconfig] missing or empty');
		}
		break;
	case 'get_header_state':
		phpSession('open_ro');
		echo json_encode((new Eq(sqlConnect()))->getHeaderState());
		break;
	case 'eq_set_curve':
		// Equalizer menu of the header: Off (0) or a curve
		if (isset($_POST['curve_id'])) {
			phpSession('open');
			$ok = false;
			if (!Eq::ctlDisabled()) {
				$cdsp = new CamillaDsp($_SESSION['camilladsp'], $_SESSION['cardnum'], $_SESSION['camilladsp_quickconv']);
				$ok = (new Eq(sqlConnect()))->selectCurve(intval($_POST['curve_id']), $cdsp);
				unset($cdsp);
			}
			phpSession('close');
			if (!$ok) {
				http_response_code(400);
			}
		}
		break;
	case 'eq_preview':
		// Hear the curve being edited without saving it
		if (isset($_POST['curve_id']) && isset($_POST['settings'])) {
			phpSession('open_ro');
			$eq = new Eq(sqlConnect());
			if (Eq::isActive() && intval($_POST['curve_id']) == $eq->getActiveId()) {
				$curve = $eq->sanitize(json_decode($_POST['settings'], true));
				$curve['name'] = $eq->getCurves()[$eq->getActiveId()];
				$cdsp = new CamillaDsp($_SESSION['camilladsp'], $_SESSION['cardnum'], $_SESSION['camilladsp_quickconv']);
				$eq->previewConfig($cdsp, $curve);
				unset($cdsp);
			}
		}
		break;
	case 'cdsp_get_config_desc':
		phpSession('open_ro');
		$cdsp = new CamillaDsp($_SESSION['camilladsp'], $_SESSION['cardnum'], $_SESSION['camilladsp_quickconv']);
		echo json_encode($cdsp->getConfigDescription($_GET['selected_config']));
		unset($cdsp);
		break;
	default:
		echo 'Unknown command';
		break;
}
