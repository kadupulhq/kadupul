// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

// include/csrf.js against a small DOM: which submissions and requests carry the
// page's Symfony CSRF token. tests/e2e/csrf-token.spec.js repeats the browser
// cases in Chromium under the real CSP.

import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';

// The file URL as filename attributes the V8 coverage of the loaded copy to
// include/csrf.js in the lcov report Sonar reads.
const sourceUrl = new URL('../../include/csrf.js', import.meta.url);
const source = readFileSync(sourceUrl, 'utf8');
const token = 'a1.b2.c3-symfony-token';
const field = '_csrf_token';
const header = 'X-CSRF-Token';
const page = 'https://kadupul.example/kadupul/graphs.php';

const sameOrigin = ['graphs.php', '/kadupul/graphs.php', '?action=save', '//kadupul.example/kadupul/graphs.php',
  'https://kadupul.example/kadupul/graphs.php', 'https://KADUPUL.example:443/kadupul/graphs.php'];
const crossOrigin = ['https://other.example/', '//other.example/collect', 'https://kadupul.example:8443/kadupul/graphs.php',
  'http://kadupul.example/kadupul/graphs.php', 'https://kadupul.example.other.example/', 'javascript:alert(1)'];

function environment({ base = page, submitter = true, csrfToken = undefined, meta = token, fetch = true, frameOrigin = undefined } = {}) {
  const nodes = [];
  const listeners = [];
  const sent = [];
  class Node {
    get baseURI() { return base; }
    appendChild(child) { child.form = this; return child; }
  }
  class Element extends Node {
    constructor(tagName, attributes = {}, form = null) {
      super();
      Object.assign(this, { tagName, attributes: { ...attributes }, form, disabled: false });
      if (attributes.value !== undefined) this.value = attributes.value;
      nodes.push(this);
    }
    getAttribute(name) { return Object.hasOwn(this.attributes, name) ? this.attributes[name] : null; }
    setAttribute(name, value) { this.attributes[name] = String(value); }
    set name(value) { this.attributes.name = value; }
    get name() { return this.attributes.name; }
    set type(value) { this.attributes.type = value; }
  }
  class HTMLFormElement extends Element {
    submit() { sent.push({ form: this, fields: fieldsOf(this) }); }
  }
  const attribute = (node, name) => Element.prototype.getAttribute.call(node, name);
  const fieldsOf = form => nodes.filter(node => node.form === form && attribute(node, 'name') === field && !node.disabled)
    .map(node => node.value);
  class Document extends Node {
    get readyState() { return 'complete'; }
    querySelector(selector) {
      assert.equal(selector, 'meta[name="csrf-token"]');
      return meta === null ? null : { attributes: { content: meta }, getAttribute: Element.prototype.getAttribute };
    }
    getElementsByTagName(tag) { return nodes.filter(node => node.tagName === tag); }
    getElementsByName(name) { return nodes.filter(node => attribute(node, 'name') === name); }
    querySelectorAll(selector) {
      assert.equal(selector, '[formaction], [formmethod]');
      return nodes.filter(node => attribute(node, 'formaction') !== null || attribute(node, 'formmethod') !== null);
    }
    createElement(tag) { return new Element(tag); }
    addEventListener(type, listener) { listeners.push([type, listener]); }
  }
  class XMLHttpRequest {
    constructor() { this.headers = {}; }
    open(method, url) { this.opened = [method, url]; }
    setRequestHeader(name, value) { this.headers[name] = value; }
    send(body) { this.sent = body; }
  }
  const fetched = [];
  const document = new Document();
  const window = {
    location: new URL(page), document, Node, Element, Document, HTMLFormElement, XMLHttpRequest, URL,
    Headers, Request, Object,
  };
  if (frameOrigin !== undefined) {
    window.location = new URL('about:srcdoc');
    window.origin = frameOrigin;
  }
  if (csrfToken !== undefined) window.csrfToken = csrfToken;
  if (submitter) window.SubmitEvent = class { get submitter() { return null; } };
  if (fetch) window.fetch = (input, init) => { fetched.push({ input, init }); return Promise.resolve(); };
  window.window = window;
  const load = () => runInNewContext(source, window, { filename: sourceUrl.href });
  load();
  const dispatch = (form, event) => {
    for (const [type, listener] of listeners) {
      if (type === 'submit') listener(event);
    }
    return fieldsOf(form);
  };
  return {
    window, sent, fetched, listeners, load,
    form: (attributes, controls = []) => {
      const form = new HTMLFormElement('form', { method: 'post', ...attributes });
      for (const control of controls) new Element(control.tag || 'input', control, form);
      return form;
    },
    button: (form, attributes) => new Element('button', { type: 'submit', ...attributes }, form),
    submit: (form, button = null) => dispatch(form, submitter ? { target: form, submitter: button } : { target: form }),
    xhr(method, url) {
      const request = new window.XMLHttpRequest();
      request.open(method, url, true);
      request.send('action=save');
      return request.headers[header];
    },
  };
}

test('same-origin POST forms get the token; GET and foreign forms do not', () => {
  const dom = environment();
  const local = [...sameOrigin, null, ''].map(action => dom.form(action === null ? {} : { action }));
  const foreign = crossOrigin.map(action => dom.form({ action }));
  const get = dom.form({ method: 'get', action: 'graphs.php' });
  const dialog = dom.form({ method: 'dialog' });
  dom.window.kadupulCsrf.protectForms();
  local.forEach(form => assert.deepEqual(dom.submit(form), [token], String(form.getAttribute('action'))));
  [...foreign, get, dialog].forEach(form => assert.deepEqual(dom.submit(form), [], String(form.getAttribute('action'))));
});

test('a submitter formaction or formmethod decides, in both directions', () => {
  const dom = environment();
  const form = dom.form({ action: 'graphs.php' });
  const foreign = dom.button(form, { formaction: 'https://evil.example/collect' });
  const asGet = dom.button(form, { formmethod: 'get' });
  const local = dom.button(form, { formaction: '/kadupul/graphs.php' });
  dom.window.kadupulCsrf.protectForms();
  assert.deepEqual(dom.submit(form, foreign), []);
  assert.deepEqual(dom.submit(form, asGet), []);
  assert.deepEqual(dom.submit(form, local), [token]);
  assert.deepEqual(dom.submit(form), [token]);

  const away = dom.form({ action: 'https://evil.example/collect' });
  const back = dom.button(away, { formaction: '/kadupul/save' });
  const post = dom.button(dom.form({ method: 'get', action: 'graphs.php' }), { formmethod: 'post' });
  assert.deepEqual(dom.submit(away), []);
  assert.deepEqual(dom.submit(away, back), [token]);
  assert.deepEqual(dom.submit(away), []);
  assert.deepEqual(dom.submit(post.form, post), [token]);
});

test('without SubmitEvent.submitter a form with any foreign submitter gets no token', () => {
  const dom = environment({ submitter: false });
  const form = dom.form({ action: 'graphs.php' });
  dom.button(form, { formaction: 'https://evil.example/collect' });
  const plain = dom.form({ action: 'graphs.php' });
  dom.window.kadupulCsrf.protectForms();
  assert.deepEqual(dom.submit(form), []);
  assert.deepEqual(dom.submit(plain), [token]);
});

test('relative targets resolve against the document base', () => {
  const dom = environment({ base: 'https://evil.example/' });
  const relative = dom.form({ action: 'graphs.php' });
  const absolute = dom.form({ action: 'https://kadupul.example/kadupul/graphs.php' });
  assert.deepEqual(dom.submit(relative), []);
  assert.deepEqual(dom.submit(absolute), [token]);
  assert.equal(dom.xhr('POST', 'graphs.php'), undefined);
  assert.equal(dom.xhr('POST', '/kadupul/graphs.php'), undefined);
  assert.equal(dom.xhr('POST', page), token);
});

test('a srcdoc frame uses the origin it inherits; an opaque origin never matches', () => {
  const frame = environment({ frameOrigin: 'https://kadupul.example' });
  assert.deepEqual(frame.submit(frame.form({ action: 'graphs.php' })), [token]);
  assert.deepEqual(frame.submit(frame.form({ action: 'https://evil.example/collect' })), []);
  assert.equal(frame.xhr('POST', 'graphs.php'), token);
  const opaque = environment({ frameOrigin: 'null' });
  assert.deepEqual(opaque.submit(opaque.form({ action: 'graphs.php' })), []);
  assert.deepEqual(opaque.submit(opaque.form({ action: 'data:text/html,x' })), []);
});

test('controls named action, method or getAttribute do not hide the real target', () => {
  const dom = environment();
  const foreign = dom.form({ action: 'https://evil.example/collect' }, [{ name: 'action', value: 'save' }, { name: 'method', value: 'post' }]);
  Object.defineProperty(foreign, 'getAttribute', { value: () => 'graphs.php' });
  Object.defineProperty(foreign, 'action', { value: 'graphs.php' });
  assert.deepEqual(dom.submit(foreign), []);
});

test('a programmatic submit() gets the same decision', () => {
  const dom = environment();
  const local = dom.form({ action: 'graphs.php' });
  const foreign = dom.form({ action: 'https://evil.example/' });
  local.submit();
  foreign.submit();
  assert.deepEqual(dom.sent.map(entry => entry.fields), [[token], []]);
});

test('a server-rendered token field keeps its value', () => {
  const dom = environment();
  const login = dom.form({ action: 'index.php' }, [{ name: field, value: 'csrf-token' }]);
  dom.window.kadupulCsrf.protectForms();
  assert.deepEqual(dom.submit(login), ['csrf-token']);
  const elsewhere = dom.form({ action: 'https://evil.example/' }, [{ name: field, value: 'csrf-token' }]);
  assert.deepEqual(dom.submit(elsewhere), []);
});

test('unsafe same-origin XHR carries the header; safe or foreign requests do not', () => {
  const dom = environment();
  for (const method of ['POST', 'post', 'PUT', 'PATCH', 'DELETE']) {
    for (const url of sameOrigin) assert.equal(dom.xhr(method, url), token, `${method} ${url}`);
    for (const url of crossOrigin) assert.equal(dom.xhr(method, url), undefined, `${method} ${url}`);
  }
  for (const method of ['GET', 'HEAD', 'OPTIONS']) {
    for (const url of sameOrigin) assert.equal(dom.xhr(method, url), undefined, `${method} ${url}`);
  }
  // A URL the parser rejects is never treated as same-origin.
  for (const url of ['http://[', 'https://kadupul.example:99999/']) {
    assert.equal(dom.window.kadupulCsrf.isLocalUrl(url), false, url);
    assert.equal(dom.xhr('POST', url), undefined, url);
    assert.deepEqual(dom.submit(dom.form({ action: url })), [], url);
  }
  const reopened = new dom.window.XMLHttpRequest();
  reopened.open('POST', 'graphs.php');
  reopened.open('POST', 'https://other.example/');
  reopened.send('');
  assert.equal(reopened.headers[header], undefined);
});

test('unsafe same-origin fetch carries the header and keeps existing headers', () => {
  const dom = environment();
  dom.window.fetch('graphs.php', { method: 'POST', headers: { 'Content-Type': 'application/json' } });
  dom.window.fetch('https://other.example/', { method: 'POST' });
  dom.window.fetch('graphs.php');
  dom.window.fetch(new Request(page, { method: 'DELETE', headers: { Accept: 'text/html' } }));
  const [local, foreign, get, request] = dom.fetched;
  assert.equal(local.init.headers.get(header), token);
  assert.equal(local.init.headers.get('content-type'), 'application/json');
  assert.equal(local.init.method, 'POST');
  assert.equal(foreign.init.headers, undefined);
  assert.equal(get.init, undefined);
  assert.equal(request.init.headers.get(header), token);
  assert.equal(request.init.headers.get('accept'), 'text/html');
});

test('loading the script again keeps one set of wrappers and takes the new token', () => {
  const dom = environment();
  const submit = dom.window.HTMLFormElement.prototype.submit;
  const open = dom.window.XMLHttpRequest.prototype.open;
  const fetch = dom.window.fetch;
  dom.window.csrfToken = 'rotated-token';
  dom.load();
  assert.equal(dom.window.HTMLFormElement.prototype.submit, submit);
  assert.equal(dom.window.XMLHttpRequest.prototype.open, open);
  assert.equal(dom.window.fetch, fetch);
  assert.equal(dom.listeners.filter(([type]) => type === 'submit').length, 1);
  assert.equal(dom.xhr('POST', 'graphs.php'), 'rotated-token');
  const form = dom.form({ action: 'graphs.php' });
  dom.window.kadupulCsrf.protectForms();
  dom.window.kadupulCsrf.update('third-token');
  assert.deepEqual(dom.submit(form), ['third-token']);
  assert.equal(dom.window.csrfMagicToken, 'third-token');
  assert.equal(dom.window.kadupulCsrf.token(), 'third-token');
  dom.window.kadupulCsrf.update('');
  assert.equal(dom.window.kadupulCsrf.token(), 'third-token');
});

test('the token comes from csrfToken, else the meta tag, and an empty token sends nothing', () => {
  assert.equal(environment({ csrfToken: 'from-variable' }).xhr('POST', 'graphs.php'), 'from-variable');
  assert.equal(environment({ meta: 'from-meta' }).xhr('POST', 'graphs.php'), 'from-meta');
  const empty = environment({ meta: null });
  assert.equal(empty.xhr('POST', 'graphs.php'), undefined);
  assert.deepEqual(empty.submit(empty.form({ action: 'graphs.php' })), []);
});
