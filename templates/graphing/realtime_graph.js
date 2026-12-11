{#
SPDX-FileCopyrightText: 2004-2026 The Cacti Group
SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
SPDX-License-Identifier: GPL-2.0-or-later
#}
var url;
var ds_step = 0;
var sizeset = false;
var count   = 0;
var realtimePopout = true;
var refreshIsLogout= false;
var refreshPage=urlPath+'/graph_realtime.php?action=countdown&size='+$('#size').val();
var refreshMSeconds=999999999;
var myCountdown = {};
var secondsLeft = document.getElementById('countdown').dataset.suffix;

function countdown_update() {
	ds_step--;

	if (ds_step < 0) {
		ds_step = $('#ds_step').val();
		imageOptionsChanged('countdown');
		sizeset = false;
	}

	setRealtimeWindowSize();

	$('#countdown').text(ds_step + secondsLeft);

	count++;

	destroy(myCountdown);

	myCountdown = setTimeout(function() {
		countdown_update();
	}, 1000);
}

$(function() {
	$('#graph_start').on('change', function () { imageOptionsChanged('timespan'); });
	$('#ds_step, #size, #thumbnails').on('change', function () { imageOptionsChanged('interval'); });
	imageOptionsChanged('init');
	myCountdown = setTimeout(function() {
		countdown_update();
	}, 1000);
});
