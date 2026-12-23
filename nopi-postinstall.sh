#!/bin/bash
################################################################################
#
# moode-nopi: the moode-player package postinstall, replayed by install.sh
#
# On the Pi, moOde migrates existing installs through the on_upgrade() blocks of
# moode-player/pkgbuild packages/moode-player/postinstall.sh. nopi never installs
# that package, so its steps are ported here, one block per upstream release, in
# upstream order. Each step runs once per DB and is recorded in nopi_postinstall;
# a fresh DB records them all unrun (the schema is already current).
#
# Upstream reviewed up to: pkgbuild c5cac9a (2026-12-29, r1039)
# Ported from r1035 on; earlier blocks are covered by install.sh's schema
# migration (Phase 4).
#
# Sourced by install.sh (Phase 4): uses $SQLDB, $SQLDB_SCHEMA, log, warn.
# Step return codes: 0 applied, 2 deferred (retried next run), other = failed.
#
################################################################################

NOPI_PI_STEPS=(
	r1035-radiocover
	r1035-thesycon
	r1035-thesycon-conf
	r1035-plugin
	r1035-stations
	r1035-first-use-help
	r1036-stations
	r1036-radio-covers
	r1036-radiocover-config
	r1036-bt-agent-rename
	r1037-stations
	r1037-dashboard-cache
	r1038-hdmi-cec
	r1038-stations
	r1038-spotify-removed
	r1038-source-ctl-rename
	r1038-spotify-svc-off
	r1038-radio-orphans
	r1039-headbox-dpkg-old
	r1039-stations
	r1039-eq-table
	nopi-upmpdcli-repo
)

# Upstream import_stations(), update mode
nopi_pi_import_stations() {
	local _zip _rc=0
	_zip=$(mktemp --suffix=.zip) || return 1
	if ! curl -fsSL -o "$_zip" "$1" 2>/dev/null; then
		rm -f "$_zip"
		return 2
	fi
	/var/www/util/station_manager.py --import --scope moode --how merge "$_zip" >/dev/null 2>&1 || _rc=1
	rm -f "$_zip"
	return $_rc
}

# Reload a table's rows from the shipped schema
nopi_pi_reload_table() {
	{
		echo "BEGIN;"
		echo "DELETE FROM $1;"
		grep "^INSERT INTO $1 " "$SQLDB_SCHEMA"
		echo "COMMIT;"
	} | sqlite3 -bail "$SQLDB" >/dev/null 2>&1
}

#------------------------------------------------------------------------------#
# r1035
#------------------------------------------------------------------------------#

# Radio Cover+ logging and rcu cache
pi_r1035_radiocover() {
	sqlite3 "$SQLDB" "DELETE FROM cfg_rcucache" || return 1
	if [ -f /var/log/moode_radiocover_plus.log ]; then
		truncate /var/log/moode_radiocover_plus.log --size 0 || return 1
	fi
	if [ -f /etc/radiocover-plus/config.txt ]; then
		sed -i 's/^LOG_LEVEL=.*/LOG_LEVEL=ERROR/' /etc/radiocover-plus/config.txt || return 1
	fi
}

# Qobuz updates: not ported. qobuzsvc=0 would switch off a working pibuz, the
# cfg_qobuz reload is done by the Phase 4 realign without losing user values,
# and the qbzd paths it removes are live pibuz 2.4+ state.

# Remove deprecated MPD option "thesycon_dsd_workaround"
pi_r1035_thesycon() {
	sqlite3 "$SQLDB" "UPDATE cfg_mpd SET param='RESERVED_48', value='' WHERE param='thesycon_dsd_workaround'"
}

# Remove the same option from mpd.conf (upstream added it to its r1035 section later)
pi_r1035_thesycon_conf() {
	[ -f /etc/mpd.conf ] || return 0
	sed -i '/thesycon_dsd_workaround/d' /etc/mpd.conf
}

# Update cfg_plugin for moode-meters, pibuz and shairport-sync version bumps
pi_r1035_plugin() {
	nopi_pi_reload_table cfg_plugin
}

pi_r1035_stations() {
	nopi_pi_import_stations "https://dl.cloudsmith.io/public/moodeaudio/m8y/raw/files/moode-stations-update_10.3.5.zip"
}

# Reset first use help (upstream: every upgrade)
pi_r1035_first_use_help() {
	sqlite3 "$SQLDB" "UPDATE cfg_system SET value='n,n,y' WHERE param='first_use_help'"
}

pi_r1036_stations() {
	nopi_pi_import_stations "https://dl.cloudsmith.io/public/moodeaudio/m8y/raw/files/moode-stations-update_10.3.6.zip"
}

# Radio covers is now a Yes/No switch (528eb6945): anything that was not 'No'
# (the old 'Radio Cover+' value) was on, and only 'Yes' counts as on now
pi_r1036_radio_covers() {
	sqlite3 "$SQLDB" "UPDATE cfg_system SET value='Yes' WHERE param='radio_covers' AND value NOT IN ('No','Yes')"
}

# Radio Cover+ settings reset to the shipped defaults, as upstream does (the
# format changed; tokens typed in the old Config screen are dropped with it).
# itunes_query_timeout -> RESERVED_42 is a param rename on id 42, done by the
# Phase 4 realign.
pi_r1036_radiocover_config() {
	install -D -m 644 "$REPO_DIR/etc/radiocover-plus/config.txt" /etc/radiocover-plus/config.txt
}

# bt-pairing-agent.py is now bt_pairing_agent.py: drop the old daemon file.
# bt-agent.service is always redeployed and restarted by install.sh.
pi_r1036_bt_agent_rename() {
	rm -f /var/www/daemon/bt-pairing-agent.py
}

# r1037: the cfg_plugin reload is the Phase 4 realign; the mpd.conf option removal
# is r1035-thesycon-conf above
pi_r1037_stations() {
	nopi_pi_import_stations "https://dl.cloudsmith.io/public/moodeaudio/m8y/raw/files/moode-stations-update_10.3.7.zip"
}

# The Dashboard cache is JSON now (dashmon): drop the old text file
pi_r1037_dashboard_cache() {
	rm -f /var/local/www/dashboard.txt
}

# r1038: the USB hot-plug rule, the Soloist confs and the PeppyMeter volume.curve
# key are deployed by install.sh; the Soloist schema, feat_bitmask, cfg_plugin and
# renderer_controls (RESERVED_145, schema id realign) are the Phase 4 realign;
# pm = ondemand comes with www.sed.conf, which install.sh deploys on every run.
# AirPlay is integrated (89793d1): upstream re-applies the moOde defaults to
# /etc/shairport-sync.conf and reloads cfg_airplay when the conf has no service_type.
# Not ported: install.sh (Phase 5c) re-runs `sysutil.sh upd-shairport-sync-conf` on
# every run and keeps the conf with --force-confold, so conf and cfg_airplay stay in
# step and a reload would only reset the user's AirPlay settings. nqptp is enabled by
# the worker with AirPlay (Phase 1k2 leaves both units disabled).
# hdmi_cec moves from the session to cfg_system on id 42, keeping the current setting.
pi_r1038_hdmi_cec() {
	local _value
	_value=$(moodeutl -d -gv hdmi_cec 2>/dev/null)
	[ "$_value" != "on" ] && _value="off"
	sqlite3 "$SQLDB" "UPDATE cfg_system SET param='hdmi_cec', value='$_value' WHERE id=42"
}

pi_r1038_stations() {
	nopi_pi_import_stations "https://dl.cloudsmith.io/public/moodeaudio/m8y/raw/files/moode-stations-update_10.3.8.zip"
}

# Spotify Connect is no longer a feature: clear its bit (FEAT_SPOTIFY = 2048).
# Upstream writes the whole mask (488439); the Phase 4 realign only ORs bits in,
# so the bit would otherwise stay set. The headphone jack enable is Pi only.
pi_r1038_spotify_removed() {
	sqlite3 "$SQLDB" "UPDATE cfg_system SET value = CAST(value AS INTEGER) & ~2048 WHERE param = 'feat_bitmask'"
}

# renderer_ctl.py is now source_ctl.py (#891): drop the old file, which the
# package removes on the Pi and the rsync deploy leaves behind
pi_r1038_source_ctl_rename() {
	rm -f /var/www/util/renderer_ctl.py
}

# The watchdog restarts librespot whenever spotifysvc is 1, whatever the feature
# bit: turn the service off too. Upstream does it in the in-place updater
# (moode-player/updates update10/install.sh), which never runs on nopi
pi_r1038_spotify_svc_off() {
	sqlite3 "$SQLDB" "UPDATE cfg_system SET value = '0' WHERE param = 'spotifysvc'"
	killall -q -s9 librespot || true
}

# Radio logos and pls files orphaned by the @fdealexa station updates: the
# rsync deploy never deletes and the station import only merges. Same files as
# upstream's postinstall (pkgbuild 48c18bb, which fixed the radio-logos path and
# the Venice globs after 4f4184d), listed by exact name; -f keeps it idempotent.
pi_r1038_radio_orphans() {
	local _n
	for _n in 'Jazz de Ville - Chill' 'Jazz de Ville - Dance' 'Jazz de Ville - Groove' 'Jazz de Ville - Jazz' \
		'Radio Paradise - Main Mix' 'Radio Paradise - World' 'Venice Classic Radio Italia'; do
		rm -f -- "/var/local/www/imagesw/radio-logos/$_n".* \
			"/var/local/www/imagesw/radio-logos/thumbs/$_n".* "/var/local/www/imagesw/radio-logos/thumbs/${_n}_sm".* \
			"/var/lib/mpd/music/RADIO/$_n".pls
	done
}

# r1039: the cfg_plugin reload is the Phase 4 realign, the headbox hold is set by
# install.sh. Remove the config an older headbox package left behind
pi_r1039_headbox_dpkg_old() {
	rm -f /usr/share/camilladsp/configs/headbox.yml.dpkg-old
}

# Holds the 10.3.8 stations too: boxes that ran r1038-stations before upstream
# published the final 10.3.8 zip (2026-12-04) catch up here
pi_r1039_stations() {
	nopi_pi_import_stations "https://dl.cloudsmith.io/public/moodeaudio/m8y/raw/files/moode-stations-update_10.3.9.zip"
}

# r1039: the CamillaDSP Equalizer curves table (cfg_eq), as the pkgbuild
# postinstall block sent with the moOde PR: created with the factory curves,
# which never overwrite an existing curve.
pi_r1039_eq_table() {
	{
		echo "BEGIN;"
		echo "CREATE TABLE IF NOT EXISTS cfg_eq (id INTEGER PRIMARY KEY, curve_name CHAR (32), settings TEXT, active BOOLEAN);"
		grep "^INSERT INTO cfg_eq " "$SQLDB_SCHEMA" | sed 's/^INSERT INTO/INSERT OR IGNORE INTO/'
		echo "COMMIT;"
	} | sqlite3 -bail "$SQLDB" >/dev/null 2>&1
}

#------------------------------------------------------------------------------#
# nopi only (no upstream counterpart)
#------------------------------------------------------------------------------#

# upmpdcli is built from source (install.sh Phase 1k3): drop the lesbonscomptes apt
# repo earlier installers added, every apt-get update waits on it when it is down
pi_nopi_upmpdcli_repo() {
	rm -f /etc/apt/sources.list.d/upmpdcli.sources /etc/apt/sources.list.d/upmpdcli.list \
		/usr/share/keyrings/lesbonscomptes.gpg
}

#------------------------------------------------------------------------------#
# Runner
#------------------------------------------------------------------------------#

nopi_postinstall_init() {
	sqlite3 "$SQLDB" "CREATE TABLE IF NOT EXISTS nopi_postinstall (id TEXT PRIMARY KEY, applied TEXT)"
}

nopi_postinstall_record() {
	sqlite3 "$SQLDB" "INSERT OR IGNORE INTO nopi_postinstall (id, applied) VALUES ('$1', '$2')"
}

# Fresh DB: nothing to migrate, record every step as already applied
nopi_postinstall_mark_all() {
	local _id
	if ! nopi_postinstall_init; then
		warn "postinstall: could not create the nopi_postinstall table"
		return 0
	fi
	for _id in "${NOPI_PI_STEPS[@]}"; do
		nopi_postinstall_record "$_id" "fresh"
	done
}

# Kept DB: run every step not recorded yet
nopi_postinstall_run() {
	local _id _rc _n=0
	if ! nopi_postinstall_init; then
		warn "postinstall: could not create the nopi_postinstall table, upstream steps skipped"
		return 0
	fi
	for _id in "${NOPI_PI_STEPS[@]}"; do
		[ -n "$(sqlite3 "$SQLDB" "SELECT 1 FROM nopi_postinstall WHERE id = '$_id'")" ] && continue
		_n=$((_n + 1))
		_rc=0
		"pi_${_id//-/_}" || _rc=$?
		case $_rc in
			0)
				nopi_postinstall_record "$_id" "$(date -Is)"
				log "postinstall: applied $_id"
				;;
			2) log "postinstall: $_id deferred (not available yet, retried next run)" ;;
			*) warn "postinstall: $_id failed (retried next run)" ;;
		esac
	done
	[ "$_n" -eq 0 ] && log "postinstall: no pending upstream step"
	return 0
}
