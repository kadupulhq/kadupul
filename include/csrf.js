/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
 * Sends the page's Symfony CSRF token with same-origin submissions. A POST form
 * gets a hidden _csrf_token field; an unsafe XMLHttpRequest or fetch() gets an
 * X-CSRF-Token header. The token is withheld from forms that submit by GET and
 * from every destination on another origin, judged by the effective target:
 * the submitter's formaction and formmethod, then the form's own, resolved
 * against the document base as the browser resolves them.
 *
 * Loading this file again, or replacing page content by AJAX, never installs a
 * second set of wrappers: the first copy stays and only takes the new token.
 * See docs/migrations/csrf-symfony.md.
 */
(function(window, document) {
	'use strict';

	var FIELD = '_csrf_token';
	var HEADER = 'X-CSRF-Token';
	var SAFE = ['GET', 'HEAD', 'OPTIONS', 'TRACE'];
	// A srcdoc frame's own location has no origin; window.origin is the one it inherits.
	var ORIGIN = window.origin || window.location.origin;

	if (window.kadupulCsrf) {
		window.kadupulCsrf.update(window.csrfToken);
		return;
	}

	var token = '';

	// Controls named "action", "method" or "getAttribute" shadow a form's own
	// properties, so DOM methods are always called through their prototypes.
	function attribute(node, name) {
		return Element.prototype.getAttribute.call(node, name);
	}

	function metaToken() {
		var meta = Document.prototype.querySelector.call(document, 'meta[name="csrf-token"]');
		return meta ? attribute(meta, 'content') || '' : '';
	}

	// An element named "baseURI" can shadow document.baseURI.
	function baseUrl() {
		var descriptor = Object.getOwnPropertyDescriptor(Node.prototype, 'baseURI');
		var base = descriptor && descriptor.get ? descriptor.get.call(document) : null;
		return typeof base === 'string' ? base : window.location.href;
	}

	function isLocalUrl(url) {
		try {
			var target = new URL(String(url), baseUrl());
			return target.origin === ORIGIN && (target.protocol === 'http:' || target.protocol === 'https:');
		} catch (error) {
			return false;
		}
	}

	// A missing or empty action submits to the current document.
	function isLocalTarget(node, name) {
		var target = attribute(node, name);
		return target === null || target === '' || isLocalUrl(target);
	}

	function isUnsafeMethod(method) {
		return SAFE.indexOf(String(method || 'GET').toUpperCase()) === -1;
	}

	function tokenFields(form) {
		var named = Document.prototype.getElementsByName.call(document, FIELD);
		var fields = [];
		for (var i = 0; i < named.length; i++) {
			if (named[i].form === form) {
				fields.push(named[i]);
			}
		}
		return fields;
	}

	function ensureField(form) {
		var fields = tokenFields(form);
		if (fields.length === 0) {
			var input = document.createElement('input');
			input.type = 'hidden';
			input.name = FIELD;
			input.setAttribute('data-kadupul-csrf', 'page');
			Node.prototype.appendChild.call(form, input);
			fields.push(input);
		}
		return fields;
	}

	// Without SubmitEvent.submitter the clicked control is unknown, so a form
	// with any foreign or non-POST submitter gets no token at all.
	function hasUnsafeSubmitter(form) {
		var controls = Document.prototype.querySelectorAll.call(document, '[formaction], [formmethod]');
		for (var i = 0; i < controls.length; i++) {
			if (controls[i].form !== form) {
				continue;
			}
			var method = attribute(controls[i], 'formmethod');
			if (!isLocalTarget(controls[i], 'formaction') || (method !== null && method.toUpperCase() !== 'POST')) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Decide for one submission and add, refresh or disable the token field.
	 * submitter is the control that submits, null for a programmatic submit,
	 * or undefined when the browser cannot say which control it was.
	 */
	function prepare(form, submitter) {
		var useSubmitter = submitter && submitter.form === form;
		var method = useSubmitter && attribute(submitter, 'formmethod') !== null
			? attribute(submitter, 'formmethod')
			: attribute(form, 'method') || 'get';
		var local = useSubmitter && attribute(submitter, 'formaction') !== null
			? isLocalTarget(submitter, 'formaction')
			: isLocalTarget(form, 'action');
		var allowed = token !== '' && method.toUpperCase() === 'POST' && local
			&& (submitter !== undefined || !hasUnsafeSubmitter(form));
		var fields = allowed ? ensureField(form) : tokenFields(form);
		for (var i = 0; i < fields.length; i++) {
			// A field the server rendered, such as the login form's stateless
			// token, keeps its value; only fields added here follow the page token.
			if (allowed && attribute(fields[i], 'data-kadupul-csrf') === 'page') {
				fields[i].value = token;
			}
			fields[i].disabled = !allowed;
		}
		return allowed;
	}

	/** Add the token to every same-origin POST form below root (the document by default). */
	function protectForms(root) {
		var forms = (root || document).getElementsByTagName('form');
		var checksSubmitter = window.SubmitEvent && 'submitter' in SubmitEvent.prototype;
		for (var i = 0; i < forms.length; i++) {
			prepare(forms[i], checksSubmitter ? null : undefined);
		}
	}

	function update(value) {
		if (typeof value === 'string' && value !== '') {
			token = value;
		}
		window.csrfToken = token;
		window.csrfMagicToken = token;
	}

	// Capture runs before page handlers, and sees every user submission.
	document.addEventListener('submit', function(event) {
		var checksSubmitter = 'submitter' in event;
		prepare(event.target, checksSubmitter ? event.submitter : undefined);
	}, true);

	// HTMLFormElement.submit(), which jQuery's .submit() also ends in, fires no
	// submit event, so it is wrapped to make the same decision first.
	var nativeSubmit = HTMLFormElement.prototype.submit;
	HTMLFormElement.prototype.submit = function() {
		prepare(this, null);
		return nativeSubmit.apply(this, arguments);
	};

	// jQuery and plain scripts both use XMLHttpRequest. A custom header from
	// another origin needs a CORS preflight, which this server does not grant.
	// The native prototype and its methods are kept here, because pace.js
	// later replaces window.XMLHttpRequest with a wrapper of its own.
	var xhrPrototype = XMLHttpRequest.prototype;
	var nativeOpen = xhrPrototype.open;
	var nativeSend = xhrPrototype.send;
	var nativeSetRequestHeader = xhrPrototype.setRequestHeader;
	xhrPrototype.open = function(method, url) {
		this.kadupulCsrfTarget = isUnsafeMethod(method) && isLocalUrl(url);
		return nativeOpen.apply(this, arguments);
	};
	xhrPrototype.send = function() {
		if (this.kadupulCsrfTarget && token !== '') {
			nativeSetRequestHeader.call(this, HEADER, token);
		}
		this.kadupulCsrfTarget = false;
		return nativeSend.apply(this, arguments);
	};

	if (typeof window.fetch === 'function') {
		var nativeFetch = window.fetch;
		window.fetch = function(input, init) {
			var request = typeof Request === 'function' && input instanceof Request ? input : null;
			var url = request ? request.url : input;
			var method = init && init.method ? init.method : (request ? request.method : 'GET');
			if (token !== '' && isUnsafeMethod(method) && isLocalUrl(url)) {
				var headers = new Headers(init && init.headers ? init.headers : (request ? request.headers : undefined));
				headers.set(HEADER, token);
				init = Object.assign({}, init || {}, { headers: headers });
			}
			return nativeFetch.call(this, input, init);
		};
	}

	update(typeof window.csrfToken === 'string' && window.csrfToken !== '' ? window.csrfToken : metaToken());

	window.kadupulCsrf = {
		field: FIELD,
		header: HEADER,
		isLocalUrl: isLocalUrl,
		protectForms: protectForms,
		token: function() {
			return token;
		},
		update: update
	};

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', function() {
			protectForms();
		});
	} else {
		protectForms();
	}
})(window, document);
