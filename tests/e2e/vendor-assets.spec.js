// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later
const path = require("node:path");
const fs = require("node:fs");
const { test, expect } = require("@playwright/test");

test.beforeEach(async ({ page }) => {
  // A real origin is required by the pager's localStorage/cookie persistence.
  await page.goto("/tests/e2e/theme-smoke.html");
});

async function load(page, ...files) {
  for (const file of files) {
    await page.addScriptTag({
      path: path.resolve(__dirname, "../../include/js", file),
    });
  }
}

test("Font Awesome legacy circle alias renders with the bundled font", async ({ page }) => {
  await page.setContent('<i id="legacy" class="fa fa-circle-thin"></i><i id="circle" class="far fa-circle"></i><i id="notch" class="fa fa-circle-notch"></i>');
  await page.addStyleTag({ url: '/include/fa/css/all.css' });
  const icons = await page.evaluate(async () => {
    await document.fonts.ready;
    return ['legacy', 'circle', 'notch'].map(id => {
      const style = getComputedStyle(document.getElementById(id), '::before');
      return {
        content: style.content,
        family: style.fontFamily,
        weight: style.fontWeight,
        fontLoaded: document.fonts.check(`${style.fontWeight} 16px ${style.fontFamily}`),
      };
    });
  });
  // Font Awesome 4 drew circle-thin as an outline, which is the regular circle.
  expect(icons[0]).toEqual(icons[1]);
  expect(icons[0].weight).toBe('400');
  expect(icons[0].content).toContain('\uf111');
  expect(icons[2].content).toContain('\uf1ce');
  expect(icons[0].family).toContain('Font Awesome 7 Free');
  expect(icons.every(icon => icon.fontLoaded)).toBe(true);
});

// graph_templates.php and graphs.php now forward to the Symfony editors, whose delete actions use POST forms with Symfony CSRF tokens.
test("graph editors forward to Symfony without legacy inline delete handlers", async () => {
  const controller = fs.readFileSync(path.resolve(__dirname, "../../graphs.php"), "utf8");
  expect(controller).not.toContain("loadPageUsingPost");
  expect(controller).toContain("LegacyPageForwarder::run(");
});

test("spike removal and dry-run requests are POSTs whose token travels in the header, not the body", async ({ page }) => {
  const source = fs.readFileSync(path.resolve(__dirname, "../../include/layout.js"), "utf8");
  const start = source.indexOf("function removeSpikes(");
  const end = source.indexOf("/** buildGraphImage", start);
  expect(start).toBeGreaterThan(-1);
  expect(end).toBeGreaterThan(start);
  await page.setContent('<img id="graph_2" graph_start="100" graph_end="200">');
  await load(page, "jquery.js");
  await page.evaluate(() => {
    window.urlPath = "/";
    window.csrfToken = "header-token";
    window.closeDateFilters = () => {};
    window.spikeRequests = [];
    $.ajax = options => {
      window.spikeRequests.push(options);
      return { done() { return this; }, fail() { return this; } };
    };
  });
  await page.addScriptTag({ content: source.slice(start, end) });
  await page.evaluate(() => {
    removeSpikes("stddev", false, 2);
    removeSpikes("fill", true, 2);
  });
  const requests = await page.evaluate(() => window.spikeRequests);
  expect(requests).toHaveLength(2);
  for (const request of requests) {
    expect(request.type).toBe("POST");
    expect(request.dataType).toBe("json");
    // include/csrf.js adds X-CSRF-Token to the XMLHttpRequest; the body carries no token.
    expect(request.data).toEqual({});
    expect(request.url).toContain("local_graph_id=2&outlier-start=100&outlier-end=200");
  }
  expect(requests[0].url).not.toContain("dryrun");
  expect(requests[1].url).toContain("dryrun=true");
});

test("DOMPurify refuses to return an in-place raw-text root selected for removal", async ({ page }) => {
  await load(page, "purify.js");
  const result = await page.evaluate(() => {
    const root = document.createElement("style");
    root.textContent = "</style><img src=x onerror=alert(1)>";
    document.body.append(root);
    let message;
    try {
      DOMPurify.sanitize(root, { IN_PLACE: true, ADD_TAGS: ["style"] });
    } catch (error) {
      message = error.message;
    }
    return { message, connected: root.isConnected, text: root.textContent };
  });
  // The refused root is detached and emptied, so the payload cannot be reused.
  expect(result).toEqual({
    message: "a node selected for removal could not be detached from its tree and cannot be safely returned; refusing to sanitize in place",
    connected: false,
    text: "",
  });
});

test("DOMPurify revisits an original node moved behind the in-place iterator", async ({ page }) => {
  await load(page, "purify.js");
  const result = await page.evaluate(() => {
    const root = document.createElement("div");
    root.innerHTML = '<b>anchor</b><span>trigger</span><img onerror="unsafe()">';
    const [anchor, trigger, image] = root.children;
    let visits = 0;
    DOMPurify.addHook("beforeSanitizeElements", node => {
      if (node === trigger) root.insertBefore(image, anchor);
      if (node === image) visits++;
    });
    const same = DOMPurify.sanitize(root, { IN_PLACE: true }) === root;
    DOMPurify.removeAllHooks();
    return { same, visits, handler: image.hasAttribute("onerror"), first: root.firstChild === image };
  });
  expect(result).toEqual({ same: true, visits: 1, handler: false, first: true });
});

test("DOMPurify neutralizes an unvisited original subtree moved outside the root", async ({ page }) => {
  await load(page, "purify.js");
  const result = await page.evaluate(() => {
    const root = document.createElement("div");
    root.innerHTML = '<b>trigger</b><section><img onerror="unsafe()"></section>';
    const [trigger, section] = root.children;
    const image = section.firstChild;
    const outside = document.createElement("div");
    DOMPurify.addHook("beforeSanitizeElements", node => {
      if (node === trigger) outside.append(section);
    });
    DOMPurify.sanitize(root, { IN_PLACE: true });
    DOMPurify.removeAllHooks();
    return { moved: section.parentNode === outside, handler: image.hasAttribute("onerror") };
  });
  expect(result).toEqual({ moved: true, handler: false });
});

test("DOMPurify abort neutralizes an original subtree moved outside the root", async ({ page }) => {
  await load(page, "purify.js");
  const result = await page.evaluate(() => {
    const root = document.createElement("div");
    root.innerHTML = '<b>trigger</b><section><a href="javascript:unsafe()">link</a><template><iframe srcdoc="unsafe"></iframe></template></section>';
    const [trigger, section] = root.children;
    const link = section.firstChild;
    const content = section.lastChild.content;
    const frame = content.firstChild;
    const outside = document.createElement("div");
    DOMPurify.addHook("beforeSanitizeElements", node => {
      if (node === trigger) {
        outside.append(section);
        throw new Error("abort after move");
      }
    });
    let message;
    try { DOMPurify.sanitize(root, { IN_PLACE: true }); } catch (error) { message = error.message; }
    DOMPurify.removeAllHooks();
    return { message, moved: section.parentNode === outside, href: link.hasAttribute("href"), srcdoc: frame.hasAttribute("srcdoc"), template: content.childNodes.length };
  });
  expect(result).toEqual({ message: "abort after move", moved: true, href: false, srcdoc: false, template: 0 });
});

test("DOMPurify drops an SVG template inside template content without reading its content", async ({ page }) => {
  await load(page, "purify.js");
  const result = await page.evaluate(() => {
    try {
      return DOMPurify.sanitize("<div><template><div><svg><g><template></template></g></svg></div></template></div>");
    } catch (error) {
      return error.message;
    }
  });
  expect(result).toBe("<div><template><div><svg><g></g></svg></div></template></div>");
});

test("DOMPurify sanitizes an in-place tree holding an SVG template", async ({ page }) => {
  await load(page, "purify.js");
  const result = await page.evaluate(() => {
    const root = document.createElement("div");
    root.innerHTML = '<svg><template></template></svg><img src="x" onerror="unsafe()">';
    document.body.append(root);
    const image = root.lastChild;
    let message = null;
    try { DOMPurify.sanitize(root, { IN_PLACE: true }); } catch (error) { message = error.message; }
    return { message, handler: image.hasAttribute("onerror"), html: root.innerHTML };
  });
  expect(result).toEqual({ message: null, handler: false, html: '<svg></svg><img src="x">' });
});

test("DOMPurify abort tears down template content holding a text node", async ({ page }) => {
  await load(page, "purify.js");
  const result = await page.evaluate(() => {
    const root = document.createElement("div");
    root.innerHTML = '<b>trigger</b><template>text<i>x</i></template><img src="x" onerror="unsafe()">';
    const [trigger, template, image] = root.children;
    const content = template.content;
    DOMPurify.addHook("beforeSanitizeElements", node => {
      if (node === trigger) throw new Error("abort with text");
    });
    let message;
    try { DOMPurify.sanitize(root, { IN_PLACE: true }); } catch (error) { message = error.message; }
    DOMPurify.removeAllHooks();
    return { message, handler: image.hasAttribute("onerror"), children: root.childNodes.length, template: content.childNodes.length };
  });
  expect(result).toEqual({ message: "abort with text", handler: false, children: 0, template: 0 });
});

test("DOMPurify abort tears down a shadow root holding a text node", async ({ page }) => {
  await load(page, "purify.js");
  const result = await page.evaluate(() => {
    const root = document.createElement("div");
    root.innerHTML = '<b>trigger</b><span></span><img src="x" onerror="unsafe()">';
    const [trigger, host, image] = root.children;
    const shadow = host.attachShadow({ mode: "open" });
    shadow.innerHTML = 'text<a href="javascript:unsafe()">link</a>';
    const link = shadow.lastChild;
    DOMPurify.addHook("beforeSanitizeElements", node => {
      if (node === trigger) throw new Error("abort with text");
    });
    let message;
    try { DOMPurify.sanitize(root, { IN_PLACE: true }); } catch (error) { message = error.message; }
    DOMPurify.removeAllHooks();
    return { message, handler: image.hasAttribute("onerror"), href: link.hasAttribute("href"), children: root.childNodes.length, shadow: shadow.childNodes.length };
  });
  expect(result).toEqual({ message: "abort with text", handler: false, href: false, children: 0, shadow: 0 });
});

test("DOMPurify abort finishes when a removed custom element empties its shadow root", async ({ page }) => {
  await load(page, "purify.js");
  const result = await page.evaluate(() => {
    customElements.define("x-greedy", class extends HTMLElement {
      disconnectedCallback() {
        const parent = this.owner;
        while (parent && parent.firstChild) parent.removeChild(parent.firstChild);
      }
    });
    const root = document.createElement("div");
    document.body.append(root);
    root.innerHTML = '<b>trigger</b><span></span><p><img src="x" onerror="unsafe()"></p>';
    const [trigger, host, escaped] = root.children;
    const image = escaped.firstChild;
    const shadow = host.attachShadow({ mode: "open" });
    shadow.innerHTML = "text<i>i</i><x-greedy></x-greedy>";
    shadow.lastChild.owner = shadow;
    const outside = document.createElement("section");
    document.body.append(outside);
    DOMPurify.addHook("beforeSanitizeElements", node => {
      if (node === trigger) {
        outside.append(escaped);
        throw new Error("abort in teardown");
      }
    });
    let message;
    try { DOMPurify.sanitize(root, { IN_PLACE: true, ADD_TAGS: ["x-greedy"] }); } catch (error) { message = error.message; }
    DOMPurify.removeAllHooks();
    return { message, children: root.childNodes.length, moved: escaped.parentNode === outside, handler: image.hasAttribute("onerror") };
  });
  expect(result).toEqual({ message: "abort in teardown", children: 0, moved: true, handler: false });
});

test("DOMPurify abort detaches text and comment children of the root", async ({ page }) => {
  await load(page, "purify.js");
  const result = await page.evaluate(() => {
    const root = document.createElement("div");
    document.body.append(root);
    root.innerHTML = '<b>trigger</b>{{constructor.constructor("unsafe()")()}}<!--<img src=x onerror=unsafe()>-->';
    const trigger = root.firstChild;
    DOMPurify.addHook("beforeSanitizeElements", node => {
      if (node === trigger) throw new Error("abort at root");
    });
    let message;
    try { DOMPurify.sanitize(root, { IN_PLACE: true, SAFE_FOR_TEMPLATES: true }); } catch (error) { message = error.message; }
    DOMPurify.removeAllHooks();
    return { message, children: root.childNodes.length };
  });
  expect(result).toEqual({ message: "abort at root", children: 0 });
});

test("DOMPurify scrubs expressions around a template element in another namespace", async ({ page }) => {
  await load(page, "purify.js");
  const result = await page.evaluate(() => {
    const config = {
      PARSER_MEDIA_TYPE: "application/xhtml+xml",
      ALLOWED_NAMESPACES: ["http://www.w3.org/1999/xhtml", "urn:x"],
      ADD_TAGS: ["template"],
      SAFE_FOR_TEMPLATES: true,
    };
    const read = run => { try { return run(); } catch (error) { return error.message; } };
    const dom = read(() => {
      const body = DOMPurify.sanitize(
        '<div xmlns="http://www.w3.org/1999/xhtml"><template xmlns="urn:x">{{a}}<b>{{c}}</b></template>{{d}}</div>',
        { ...config, RETURN_DOM: true },
      );
      return { templates: body.getElementsByTagNameNS("urn:x", "template").length, text: body.textContent };
    });
    const root = document.createElementNS("urn:x", "template");
    root.textContent = "{{a}}";
    document.body.append(root);
    const inPlace = read(() => { DOMPurify.sanitize(root, { ...config, IN_PLACE: true }); return root.textContent; });
    return { dom, inPlace };
  });
  expect(result).toEqual({
    dom: { templates: 1, text: "   " },
    inPlace: " ",
  });
});

test("DOMPurify sanitizes an in-place HTML element named TEMPLATE that is not a template", async ({ page }) => {
  await load(page, "purify.js");
  const result = await page.evaluate(() => {
    const root = document.createElement("div");
    document.body.append(root);
    const element = document.createElementNS("http://www.w3.org/1999/xhtml", "TEMPLATE");
    root.append(element);
    root.insertAdjacentHTML("beforeend", '<img src="x" onerror="unsafe()">');
    const image = root.lastChild;
    let message = null;
    try { DOMPurify.sanitize(root, { IN_PLACE: true }); } catch (error) { message = error.message; }
    return { message, template: element instanceof HTMLTemplateElement, handler: image.hasAttribute("onerror") };
  });
  expect(result).toEqual({ message: null, template: false, handler: false });
});

test("DOMPurify applies the XHTML SMIL value guard when an attribute hook force-keeps", async ({ page }) => {
  await load(page, "purify.js");
  const result = await page.evaluate(() => {
    const config = { PARSER_MEDIA_TYPE: "application/xhtml+xml", ADD_TAGS: ["animate"], ADD_ATTR: ["attributeName"] };
    DOMPurify.setConfig(config);
    const valid = DOMPurify.isValidAttribute("animate", "attributeName", "href");
    DOMPurify.addHook("uponSanitizeAttribute", (_node, event) => { event.forceKeepAttr = true; });
    const clean = DOMPurify.sanitize('<svg xmlns="http://www.w3.org/2000/svg"><animate attributeName="href" /></svg>');
    DOMPurify.removeAllHooks();
    DOMPurify.clearConfig();
    return { valid, clean };
  });
  expect(result.valid).toBe(false);
  expect(result.clean).toContain("animate");
  expect(result.clean).not.toContain("attributeName");
});

for (const tree of ["shadow", "template"]) {
  test(`DOMPurify scrubs merged template expressions before the ${tree} completion hook`, async ({ page }) => {
    await load(page, "purify.js");
    const result = await page.evaluate(tree => {
      const root = document.createElement("div");
      const template = document.createElement("template");
      if (tree === "template") root.append(template);
      const fragment = tree === "shadow" ? root.attachShadow({ mode: "open" }) : template.content;
      fragment.append(document.createTextNode("$"), document.createElement("object"), document.createTextNode("{unsafe()}"));
      // The new per-fragment scrub must use the cached prototype method too.
      fragment.normalize = () => { throw new Error("clobbered normalize"); };
      let observed;
      DOMPurify.addHook("afterSanitizeShadowDOM", node => {
        if (node === fragment) observed = node.textContent;
      });
      DOMPurify.sanitize(root, { IN_PLACE: true, SAFE_FOR_TEMPLATES: true });
      DOMPurify.removeAllHooks();
      return { observed, text: fragment.textContent };
    }, tree);
    expect(result.observed).toBeDefined();
    expect(result.observed).not.toContain("${");
    expect(result.text).not.toContain("${");
  });
}

test("DOMPurify abort clears shadow and template trees and unsafe URI attributes", async ({ page }) => {
  await load(page, "purify.js");
  const result = await page.evaluate(() => {
    const root = document.createElement("div");
    const shadow = root.attachShadow({ mode: "open" });
    shadow.innerHTML = '<a href="javascript:alert(1)">link</a><template><iframe srcdoc="unsafe"></iframe></template><script>unsafe</script>';
    const link = shadow.firstChild;
    const content = shadow.querySelector("template").content;
    const frame = content.firstChild;
    DOMPurify.addHook("beforeSanitizeElements", () => { throw new Error("abort"); });
    let message;
    try { DOMPurify.sanitize(root, { IN_PLACE: true }); } catch (error) { message = error.message; }
    DOMPurify.removeAllHooks();
    return { message, shadow: shadow.childNodes.length, template: content.childNodes.length, href: link.hasAttribute("href"), srcdoc: frame.hasAttribute("srcdoc") };
  });
  expect(result).toEqual({ message: "abort", shadow: 0, template: 0, href: false, srcdoc: false });
});

test("DOMPurify severs non-light patch linkage before the first sanitization hook", async ({ page }) => {
  await load(page, "purify.js");
  const result = await page.evaluate(() => {
    const root = document.createElement("div");
    const shadow = root.attachShadow({ mode: "open" });
    shadow.innerHTML = '<span for="target" patchsrc="/patch"></span><template><span for="target" patchsrc="/patch"></span></template>';
    const nodes = [shadow.firstChild, shadow.lastChild.content.firstChild];
    let observed;
    DOMPurify.addHook("beforeSanitizeElements", () => {
      if (!observed) observed = nodes.map(node => [node.hasAttribute("for"), node.hasAttribute("patchsrc")]);
    });
    DOMPurify.sanitize(root, { IN_PLACE: true });
    DOMPurify.removeAllHooks();
    return observed;
  });
  expect(result).toEqual([[false, false], [false, false]]);
});

for (const tree of ["shadow", "template"]) {
  for (const method of ["hasAttribute", "removeAttribute"]) {
    test(`DOMPurify linkage prepass tolerates ${method} clobbering in ${tree}`, async ({ page }) => {
      await load(page, "purify.js");
      const result = await page.evaluate(({ tree, method }) => {
        const root = document.createElement("div");
        let container;
        if (tree === "shadow") {
          container = root.attachShadow({ mode: "open" });
        } else {
          const template = document.createElement("template");
          root.append(template);
          container = template.content;
        }
        const form = document.createElement("form");
        form.setAttribute("patchsrc", "/patch");
        form.setAttribute("for", "target");
        form.innerHTML = `<input name="${method}">`;
        container.append(form);
        const clobbered = typeof form[method] !== "function";
        let observed;
        DOMPurify.addHook("beforeSanitizeElements", () => {
          if (!observed) observed = ["patchsrc", "for"].map(name => Element.prototype.hasAttribute.call(form, name));
        });
        DOMPurify.sanitize(root, { IN_PLACE: true });
        DOMPurify.removeAllHooks();
        return { clobbered, observed };
      }, { tree, method });
      expect(result).toEqual({ clobbered: true, observed: [false, false] });
    });
  }
}

test("DOMPurify sanitizes a shadow root inside a light-DOM template once", async ({ page }) => {
  await load(page, "purify.js");
  const result = await page.evaluate(() => {
    const root = document.createElement("div");
    const template = document.createElement("template");
    root.append(template);
    const host = document.createElement("div");
    template.content.append(host);
    const shadow = host.attachShadow({ mode: "open" });
    shadow.innerHTML = '<img onerror="unsafe()">';
    let calls = 0;
    DOMPurify.addHook("beforeSanitizeShadowDOM", node => { if (node === shadow) calls++; });
    DOMPurify.sanitize(root, { IN_PLACE: true });
    DOMPurify.removeAllHooks();
    return { calls, handler: shadow.firstChild.hasAttribute("onerror") };
  });
  expect(result).toEqual({ calls: 1, handler: false });
});

test("D3 quantileIndex ignores invalid members while retaining original indexes", async ({ page }) => {
  await load(page, "d3.js");
  const result = await page.evaluate(() => {
    const values = [null, 1, NaN, 3, undefined];
    function* iterable() { yield* values; }
    return {
      array: d3.quantileIndex(values, 0.5),
      set: d3.quantileIndex(new Set(values), 0.5),
      generator: d3.quantileIndex(iterable(), 0.5),
      accessor: d3.quantileIndex(values.map(value => ({ value })), 0.5, row => row.value),
      invalid: d3.quantileIndex([null, NaN, undefined], 0.5),
      bounds: [d3.quantileIndex(values, 0), d3.quantileIndex(values, 1)],
    };
  });
  expect(result).toEqual({ array: 1, set: 1, generator: 1, accessor: 1, invalid: -1, bounds: [1, 3] });
});

test("DOMPurify final template scrub includes a template root", async ({ page }) => {
  const source = fs.readFileSync(path.resolve(__dirname, "../../include/js/purify.js"), "utf8");
  const anchor = "DOMPurify.setConfig = function() {";
  expect(source.split(anchor)).toHaveLength(2);
  await page.addScriptTag({ content: source.replace(anchor, "    DOMPurify.testTemplateScrub = _scrubTemplateExpressions2;\n" + anchor) });
  const result = await page.evaluate(() => {
    const root = document.createElement("template");
    root.content.append(document.createTextNode("{{"), document.createTextNode("unsafe}}"));
    DOMPurify.setConfig({ SAFE_FOR_TEMPLATES: true });
    DOMPurify.testTemplateScrub(root);
    return root.content.textContent;
  });
  expect(result).toBe(" ");
});

test("DOMPurify discarded template cleanup tolerates a missing constructor", async ({ page }) => {
  await page.evaluate(() => { window.HTMLTemplateElement = undefined; });
  await load(page, "purify.js");
  const result = await page.evaluate(() => {
    const root = document.createElement("div");
    root.innerHTML = '<section><template><img onerror="window.__discardedTemplate = true"></template></section>';
    const section = root.firstChild;
    const img = section.firstChild.content.firstChild;
    DOMPurify.sanitize(root, { IN_PLACE: true, KEEP_CONTENT: false, FORBID_TAGS: ["section"] });
    return { detached: section.parentNode === null, handler: img.hasAttribute("onerror") };
  });
  expect(result).toEqual({ detached: true, handler: false });
});

for (const phase of ["afterSanitizeElements", "customAfterElements", "beforeSanitizeAttributes", "uponSanitizeAttribute", "afterSanitizeAttributes"]) {
  for (const tree of ["light", "template", "shadow"]) {
    test(`DOMPurify defuses ${phase} detached subtrees in ${tree} trees`, async ({ page }) => {
      await load(page, "purify.js");
      const result = await page.evaluate(({ phase, tree }) => {
        const root = document.createElement("div");
        let container = root;
        if (tree === "template") {
          const template = document.createElement("template");
          root.append(template);
          container = template.content;
        } else if (tree === "shadow") {
          container = root.attachShadow({ mode: "open" });
        }
        const target = document.createElement(phase === "customAfterElements" ? "test-card" : "section");
        target.setAttribute("title", "safe");
        target.innerHTML = '<img onerror="window.__detachedHookEvent = true">';
        const img = target.firstChild;
        container.append(target);
        let calls = 0;
        const hook = phase === "customAfterElements" ? "afterSanitizeElements" : phase;
        DOMPurify.addHook(hook, (node) => {
          if (node === target) { calls++; node.remove(); }
        });
        DOMPurify.sanitize(root, { IN_PLACE: true, CUSTOM_ELEMENT_HANDLING: { tagNameCheck: /^test-card$/ } });
        DOMPurify.removeAllHooks();
        return { calls, detached: target.parentNode === null, handler: img.hasAttribute("onerror") };
      }, { phase, tree });
      expect(result).toEqual({ calls: 1, detached: true, handler: false });
    });
  }
}

test("DOMPurify template scrubbing tolerates a missing template constructor", async ({ page }) => {
  await page.evaluate(() => { window.HTMLTemplateElement = undefined; });
  await load(page, "purify.js");
  const result = await page.evaluate(() => {
    const root = document.createElement("div");
    root.innerHTML = '<template><span>{{unsafe}}</span></template><b>safe</b>';
    DOMPurify.sanitize(root, { IN_PLACE: true, SAFE_FOR_TEMPLATES: true });
    return { templateText: root.querySelector("template").content.textContent, text: root.querySelector("b").textContent };
  });
  expect(result).toEqual({ templateText: " ", text: "safe" });
});

test("DOMPurify final template scrub handles deeply nested fragments without recursion", async ({ page }) => {
  // Expose the production closure only in this isolated test, exercising the final
  // scrub independently of the separate element-sanitization traversal.
  const source = fs.readFileSync(path.resolve(__dirname, "../../include/js/purify.js"), "utf8");
  const anchor = "DOMPurify.setConfig = function() {";
  expect(source.split(anchor)).toHaveLength(2);
  await page.addScriptTag({ content: source.replace(anchor, "    DOMPurify.testTemplateScrub = _scrubTemplateExpressions2;\n" + anchor) });
  const result = await page.evaluate(() => {
    const root = document.createElement("div");
    let container = root;
    for (let depth = 0; depth < 12000; depth++) {
      const template = document.createElement("template");
      container.append(template);
      container = template.content;
    }
    container.append(document.createTextNode("{{"), document.createTextNode("unsafe}}"));
    DOMPurify.setConfig({ SAFE_FOR_TEMPLATES: true });
    DOMPurify.testTemplateScrub(root);
    return container.textContent;
  });
  expect(result).toBe(" ");
});

test("DOMPurify iterative shadow traversal runs nested hooks once in depth-first order", async ({ page }) => {
  await load(page, "purify.js");
  const result = await page.evaluate(() => {
    const root = document.createElement("div");
    const outer = root.attachShadow({ mode: "open" });
    const template = document.createElement("template");
    outer.append(template);
    const host = document.createElement("div");
    template.content.append(host);
    const inner = host.attachShadow({ mode: "open" });
    inner.innerHTML = '<img onerror="unsafe()">';
    const names = new Map([[outer, "outer"], [template.content, "template"], [inner, "inner"]]);
    const events = [];
    DOMPurify.addHook("beforeSanitizeShadowDOM", node => events.push("before:" + names.get(node)));
    DOMPurify.addHook("afterSanitizeShadowDOM", node => events.push("after:" + names.get(node)));
    DOMPurify.sanitize(root, { IN_PLACE: true });
    DOMPurify.removeAllHooks();
    return events;
  });
  expect(result).toEqual(["before:outer", "before:template", "before:inner", "after:inner", "after:template", "after:outer"]);
});

for (const mode of ["in-place", "string", "shadow-template"]) {
  test(`DOMPurify public sanitizer handles deep ${mode} input without recursion`, async ({ page }) => {
    await load(page, "purify.js");
    const result = await page.evaluate((mode) => {
      const depth = 12000;
      if (mode === "string") {
        const clean = DOMPurify.sanitize('<div>' + '<template>'.repeat(depth) + '<img onerror="unsafe()">' + '</template>'.repeat(depth) + '</div>');
        return { unsafe: clean.includes("onerror"), retained: clean.includes("<img") };
      }
      const root = document.createElement("div");
      let container = root;
      for (let i = 0; i < depth; i++) {
        const template = document.createElement("template");
        container.append(template);
        container = template.content;
        if (mode === "shadow-template" && i % 100 === 0) {
          const host = document.createElement("div");
          container.append(host);
          container = host.attachShadow({ mode: "open" });
        }
      }
      const img = document.createElement("img");
      img.setAttribute("onerror", "unsafe()");
      container.append(img);
      DOMPurify.sanitize(root, { IN_PLACE: true });
      return { unsafe: img.hasAttribute("onerror"), retained: img.parentNode === container };
    }, mode);
    expect(result).toEqual({ unsafe: false, retained: true });
  });
}

for (const detached of [false, true]) {
  test(`DOMPurify failed shadow prepass neutralizes ${detached ? "removed" : "attached"} trees`, async ({ page }) => {
    await load(page, "purify.js");
    const result = await page.evaluate((detached) => {
      const root = document.createElement("div");
      const shadow = root.attachShadow({ mode: "open" });
      const section = document.createElement("section");
      section.innerHTML = '<img onerror="window.__shadowEvent = true"><template><img onerror="window.__templateEvent = true"></template>';
      const img = section.firstChild;
      const templateImg = section.lastChild.content.firstChild;
      const nestedHost = document.createElement("div");
      const nestedShadow = nestedHost.attachShadow({ mode: "open" });
      nestedShadow.innerHTML = '<img onerror="window.__nestedEvent = true">';
      const nestedImg = nestedShadow.firstChild;
      section.append(nestedHost);
      const stop = document.createElement("span");
      shadow.append(section, stop);
      DOMPurify.addHook("beforeSanitizeElements", (node) => {
        if (node === (detached ? stop : section)) throw new Error("test shadow abort");
      });
      let message = "";
      try {
        DOMPurify.sanitize(root, { IN_PLACE: true, KEEP_CONTENT: false, FORBID_TAGS: detached ? ["section"] : [] });
      } catch (error) {
        message = error.message;
      } finally {
        DOMPurify.removeAllHooks();
      }
      return { message, detached: section.parentNode === null, handlers: [img, templateImg, nestedImg].map((node) => node.hasAttribute("onerror")) };
    }, detached);
    expect(result.message).toBe("test shadow abort");
    if (detached) expect(result.detached).toBe(true);
    expect(result.handlers).toEqual([false, false, false]);
  });
}

test("DOMPurify rejects nested policy sanitization before configuration mutation", async ({ page }) => {
  await load(page, "purify.js");
  const result = await page.evaluate(() => {
    let message = "";
    const policy = trustedTypes.createPolicy("nested-policy-regression", {
      createHTML(value) {
        return DOMPurify.sanitize(value, { TRUSTED_TYPES_POLICY: null });
      },
      createScriptURL(value) { return value; },
    });
    try {
      DOMPurify.sanitize("<b>outer</b>", { TRUSTED_TYPES_POLICY: policy, RETURN_TRUSTED_TYPE: true });
    } catch (error) {
      message = error.message;
    }
    const recovered = DOMPurify.sanitize("<b>recovered</b>", { RETURN_TRUSTED_TYPE: true });
    return { message, recovered: String(recovered), trusted: trustedTypes.isHTML(recovered) };
  });
  expect(result.message).toContain("must not call DOMPurify.sanitize");
  expect(result.recovered).toBe("<b>recovered</b>");
  expect(result.trusted).toBe(true);
});

test("D3 quantileIndex preserves empty-input and invalid-input behavior", async ({ page }) => {
  await load(page, "d3.js");
  const result = await page.evaluate(() => {
    const empty = [0, 0.5, 1].map((p) => d3.quantileIndex([], p));
    let nullRejected = false;
    try { d3.quantileIndex(null, 0.5); } catch (error) { nullRejected = error instanceof TypeError; }
    return { empty, nullRejected, nan: d3.quantileIndex(null, NaN) === undefined };
  });
  expect(result).toEqual({ empty: [-1, -1, -1], nullRejected: true, nan: true });
});

test("DOMPurify scopes caller Trusted Types policy to its configuration", async ({ page }) => {
  await load(page, "purify.js");
  const result = await page.evaluate(() => {
    let calls = 0;
    const policy = trustedTypes.createPolicy("kadupul-regression", {
      createHTML(value) { calls++; return value; },
      createScriptURL(value) { return value; },
    });
    DOMPurify.sanitize("<b>first</b>", { TRUSTED_TYPES_POLICY: policy });
    const beforeDefault = calls;
    const normal = DOMPurify.sanitize("<b>second</b>", { RETURN_TRUSTED_TYPE: true });
    const defaultCalls = calls - beforeDefault;
    DOMPurify.setConfig({ TRUSTED_TYPES_POLICY: policy, RETURN_TRUSTED_TYPE: true });
    const beforePersistent = calls;
    DOMPurify.sanitize("<b>persistent</b>");
    const persistentCalls = calls - beforePersistent;
    DOMPurify.clearConfig();
    const beforeClear = calls;
    DOMPurify.sanitize("<b>cleared</b>", { RETURN_TRUSTED_TYPE: true });
    const clearedCalls = calls - beforeClear;
    const optedOut = DOMPurify.sanitize("<b>plain</b>", { TRUSTED_TYPES_POLICY: null, RETURN_TRUSTED_TYPE: true });
    return { defaultCalls, persistentCalls, clearedCalls, trusted: trustedTypes.isHTML(normal), optedOut: typeof optedOut };
  });
  expect(result.defaultCalls).toBe(0);
  expect(result.persistentCalls).toBeGreaterThan(0);
  expect(result.clearedCalls).toBe(0);
  expect(result.trusted).toBe(true);
  expect(result.optedOut).toBe("string");
});

for (const abort of [false, true]) {
  test(`DOMPurify retains prior outer removals across a nested call (abort=${abort})`, async ({ page }) => {
    await load(page, "purify.js");
    const result = await page.evaluate((abort) => {
      const root = document.createElement("div");
      root.innerHTML = '<section><img onerror="window.__removedEvent=true"></section><b>trigger</b>';
      const removed = root.firstChild;
      const img = removed.firstChild;
      let nested = false;
      DOMPurify.addHook("beforeSanitizeElements", (node) => {
        if (node.nodeName === "B" && !nested) {
          nested = true;
          try {
            DOMPurify.sanitize("<i>nested</i>");
          } catch (error) {
            if (!abort || error.message !== "fixture abort") throw error;
          }
        } else if (node.nodeName === "I" && abort) {
          throw new Error("fixture abort");
        }
      });
      DOMPurify.sanitize(root, { IN_PLACE: true, FORBID_TAGS: ["section"], KEEP_CONTENT: false });
      DOMPurify.removeAllHooks();
      return { nested, detached: removed.parentNode === null, handler: img.hasAttribute("onerror"), tracked: DOMPurify.removed.some((entry) => entry.element === removed) };
    }, abort);
    expect(result).toEqual({ nested: true, detached: true, handler: false, tracked: true });
  });
}

test("D3 quantileIndex handles arrays, sets and single-use iterators", async ({ page }) => {
  await load(page, "d3.js");
  const result = await page.evaluate(() => {
    const values = [30, 10, 20];
    const collect = (factory) => [0, 0.5, 1].map((p) => d3.quantileIndex(factory(), p));
    const array = collect(() => values);
    const set = collect(() => new Set(values));
    const generator = collect(() => (function* () { yield* values; })());
    const objects = (function* () { yield { n: 30 }; yield { n: 10 }; yield { n: 20 }; })();
    const accessor = d3.quantileIndex(objects, 0.5, (value, index, materialized) => {
      if (materialized[index] !== value) throw new Error("Invalid accessor collection");
      return value.n;
    });
    return { array, set, generator, accessor };
  });
  expect(result).toEqual({ array: [1, 2, 0], set: [1, 2, 0], generator: [1, 2, 0], accessor: 2 });
});

test("DOMPurify discarded subtrees respect explicit forbidden attributes", async ({ page }) => {
  await load(page, "purify.js");
  const result = await page.evaluate(() => {
    const root = document.createElement("div");
    root.innerHTML = '<section><img onerror="window.__discardedEvent = true" title="safe"></section>';
    const removed = root.firstChild;
    const img = removed.firstChild;
    DOMPurify.sanitize(root, {
      IN_PLACE: true,
      KEEP_CONTENT: false,
      FORBID_TAGS: ["section"],
      ADD_ATTR: ["onerror"],
      FORBID_ATTR: ["onerror"],
    });
    return { detached: removed.parentNode === null, handler: img.hasAttribute("onerror"), title: img.getAttribute("title") };
  });
  expect(result).toEqual({ detached: true, handler: false, title: "safe" });
});

for (const hook of ["beforeSanitizeElements", "uponSanitizeElement"]) {
  for (const tree of ["light", "template", "shadow"]) {
    test(`DOMPurify reentrant ${hook} preserves in-place cleanup in ${tree} trees`, async ({ page }) => {
      await load(page, "purify.js");
      const result = await page.evaluate(({ hook, tree }) => {
        const root = document.createElement("div");
        let container = root;
        if (tree === "template") {
          const template = document.createElement("template");
          root.append(template);
          container = template.content;
        } else if (tree === "shadow") {
          container = root.attachShadow({ mode: "open" });
        }
        const removed = document.createElement("section");
        removed.innerHTML = '<img onerror="window.__detachedEvent = true">';
        container.append(removed);
        const img = removed.firstChild;
        let calls = 0;
        DOMPurify.addHook(hook, (node) => {
          if (node === removed) {
            calls++;
            DOMPurify.sanitize("<b>nested safe input</b>");
            node.remove();
          }
        });
        DOMPurify.sanitize(root, { IN_PLACE: true });
        DOMPurify.removeAllHooks();
        return { calls, detached: removed.parentNode === null, handler: img.hasAttribute("onerror") };
      }, { hook, tree });
      expect(result).toEqual({ calls: 1, detached: true, handler: false });
    });
  }
}

test("jQuery UI legacy escapeSelector fallback does not recurse", async ({
  page,
}) => {
  await load(page, "jquery.js");
  await page.evaluate(() => {
    delete $.escapeSelector;
  });
  await load(page, "jquery-ui.js");
  expect(await page.evaluate(() => $.escapeSelector("panel two"))).toBe(
    "panel\\ two",
  );
});

for (const method of ["querySelectorAll", "normalize"]) {
  test(`DOMPurify template scrubbing tolerates a form-associated ${method} clobber`, async ({
    page,
  }) => {
    await page.setContent(
      `<form id="clobber-target"><template><span>{{</span><span>unsafe}}</span></template><img onerror="window.__unsafe = true"></form><input form="clobber-target" name="${method}">`,
    );
    await load(page, "purify.js");
    const result = await page.evaluate((method) => {
      const form = document.getElementById("clobber-target");
      const clobbered = typeof form[method] !== "function";
      DOMPurify.sanitize(form, { IN_PLACE: true, SAFE_FOR_TEMPLATES: true });
      const template = Element.prototype.querySelector.call(form, "template");
      return {
        clobbered,
        handlers: Element.prototype.querySelectorAll.call(form, "[onerror]")
          .length,
        text: template.content.textContent,
      };
    }, method);
    expect(result.clobbered).toBe(true);
    expect(result.handlers).toBe(0);
    expect(result.text).not.toContain("{{");
  });
}

test("DOMPurify table reorder check tolerates a form-associated querySelectorAll clobber", async ({
  page,
}) => {
  await page.setContent(
    '<form id="clobber-target"><b>a{</b><i>{b</i><table><tbody><tr><td>cell</td></tr></tbody></table><img onerror="window.__unsafe = true"></form><input form="clobber-target" name="querySelectorAll">',
  );
  await load(page, "purify.js");
  const result = await page.evaluate(() => {
    const form = document.getElementById("clobber-target");
    const clobbered = typeof form.querySelectorAll !== "function";
    let message = "";
    try {
      DOMPurify.sanitize(form, { IN_PLACE: true, SAFE_FOR_TEMPLATES: true });
    } catch (error) {
      message = error.message;
    }
    return {
      clobbered,
      message,
      text: form.textContent,
      handlers: Element.prototype.querySelectorAll.call(form, "[onerror]")
        .length,
    };
  });
  expect(result).toEqual({
    clobbered: true,
    message: "",
    text: "a {bcell",
    handlers: 0,
  });
});

for (const tree of ["shadow", "template"]) {
  test(`DOMPurify sanitizes ${tree} selectedcontent again after the walk`, async ({
    page,
  }) => {
    await load(page, "purify.js");
    const result = await page.evaluate((tree) => {
      const root = document.createElement("div");
      let fragment;
      if (tree === "shadow") {
        fragment = root.attachShadow({ mode: "open" });
      } else {
        const template = document.createElement("template");
        root.append(template);
        fragment = template.content;
      }
      const mirror = document.createElement("selectedcontent");
      const last = document.createElement("span");
      fragment.append(mirror, last);
      DOMPurify.addHook("afterSanitizeElements", (node) => {
        // Stands in for the engine copying an option the walk has not reached.
        if (node === last)
          mirror.innerHTML =
            '<b>copy</b><img onerror="unsafe()"><iframe></iframe>';
      });
      DOMPurify.sanitize(root, {
        IN_PLACE: true,
        ADD_TAGS: ["selectedcontent"],
      });
      DOMPurify.removeAllHooks();
      return {
        text: mirror.textContent,
        handlers: mirror.querySelectorAll("[onerror]").length,
        frames: mirror.querySelectorAll("iframe").length,
      };
    }, tree);
    expect(result).toEqual({ text: "copy", handlers: 0, frames: 0 });
  });
}

test("DOMPurify scrubs an in-place text node", async ({ page }) => {
  await load(page, "purify.js");
  const result = await page.evaluate(() => {
    const text = document.createTextNode("a{{unsafe}}b");
    const returned = DOMPurify.sanitize(text, {
      IN_PLACE: true,
      SAFE_FOR_TEMPLATES: true,
    });
    return { same: returned === text, data: text.data };
  });
  // Upstream drops everything before a closing marker as well.
  expect(result).toEqual({ same: true, data: " b" });
});

for (const fragment of ["%", "%E0%A4%A", "panel%20two"]) {
  test(`tabs tolerate encoded or malformed fragments: ${fragment}`, async ({
    page,
  }) => {
    await page.setContent(
      '<div id="tabs"><ul><li><a href="#first">First</a></li><li><a href="#panel%20two">Second</a></li><li><a href="#%">Missing malformed panel</a></li></ul><div id="first">One</div><div id="panel two">Two</div></div>',
    );
    await page.evaluate((hash) => {
      location.hash = hash;
    }, fragment);
    await load(page, "jquery.js", "jquery-ui.js");
    const active = await page.evaluate(() => {
      $("#tabs").tabs();
      return $("#tabs").tabs("option", "active");
    });
    expect(active).toBe({ "%": 2, "%E0%A4%A": 0, "panel%20two": 1 }[fragment]);
  });
}

test("tabs retain locality checks without URL or CSS.escape constructors", async ({
  page,
}) => {
  await page.setContent(
    '<div id="tabs"><ul><li><a href="#first">First</a></li></ul><div id="first">One</div></div>',
  );
  await load(page, "jquery.js", "jquery-ui.js");
  const result = await page.evaluate(() => {
    window.URL = undefined;
    window.CSS.escape = undefined;
    $("#tabs").tabs();
    const tabs = $("#tabs").tabs("instance");
    const anchor = document.createElement("a");
    anchor.href = location.href.split("#")[0] + "#first";
    const local = tabs._isLocal(anchor);
    anchor.hostname = "example.invalid";
    return { local, remote: tabs._isLocal(anchor) };
  });
  expect(result).toEqual({ local: true, remote: false });
});

test("DOMPurify removes executable content in nested attached shadow trees", async ({
  page,
}) => {
  await load(page, "purify.js");
  const result = await page.evaluate(() => {
    const root = document.createElement("div");
    const host = document.createElement("div");
    root.append(host);
    const shadow = host.attachShadow({ mode: "open" });
    const inner = document.createElement("div");
    shadow.append(inner);
    const nested = inner.attachShadow({ mode: "open" });
    nested.innerHTML =
      '<b>safe</b><img src=x onerror="alert(1)"><script>alert(1)</script>';
    DOMPurify.sanitize(root, { IN_PLACE: true });
    return {
      text: nested.querySelector("b").textContent,
      scripts: nested.querySelectorAll("script").length,
      handlers: nested.querySelectorAll("[onerror]").length,
    };
  });
  expect(result).toEqual({ text: "safe", scripts: 0, handlers: 0 });
});

test("DOMPurify keeps harmless markup and strips executable HTML and SVG", async ({
  page,
}) => {
  await load(page, "purify.js");
  const result = await page.evaluate(() => {
    const html = DOMPurify.sanitize(
      '<b>safe</b><img src=x onerror="alert(1)"><script>alert(1)</script><svg><a xlink:href="javascript:alert(1)">link</a></svg>',
    );
    const root = document.createElement("div");
    root.innerHTML = html;
    return {
      version: DOMPurify.version,
      text: root.querySelector("b").textContent,
      scripts: root.querySelectorAll("script").length,
      handlers: root.querySelectorAll("[onerror]").length,
      unsafeLinks: [...root.querySelectorAll("a")].some((a) =>
        /javascript:/i.test(a.getAttribute("xlink:href") || ""),
      ),
    };
  });
  expect(result).toEqual({
    version: "3.5.2",
    text: "safe",
    scripts: 0,
    handlers: 0,
    unsafeLinks: false,
  });
});

test("jQuery UI preserves the legacy button API and multiselect integration", async ({
  page,
}) => {
  await page.setContent(
    '<button id="button">Settings</button><div id="dialog">Dialog</div><select id="select" multiple><option value="1">One</option><option value="2">Two</option></select>',
  );
  await load(
    page,
    "jquery.js",
    "jquery-ui.js",
    "jquery.multiselect.js",
    "jquery.multiselect.filter.js",
  );
  const result = await page.evaluate(() => {
    $("#button").button({ icons: { primary: "ui-icon-gear" }, text: false });
    $("#dialog").dialog({ autoOpen: false }).dialog("open");
    const open = $("#dialog").dialog("isOpen");
    $("#dialog").dialog("close");
    $("#select").multiselect().multiselectfilter();
    $("#select").multiselect("checkAll");
    return {
      version: $.ui.version,
      compat: $.uiBackCompat,
      icon: $("#button .ui-icon-gear").length,
      open,
      closed: !$("#dialog").dialog("isOpen"),
      selected: $("#select").val(),
      filter: $(".ui-multiselect-filter input").length,
    };
  });
  expect(result).toEqual({
    version: "1.14.2",
    compat: true,
    icon: 1,
    open: true,
    closed: true,
    selected: ["1", "2"],
    filter: 1,
  });
});

test("tablesorter core, widgets and pager work together", async ({ page }) => {
  await page.setContent(
    '<table id="table"><thead><tr><th>Value</th></tr></thead><tbody><tr><td>3</td></tr><tr><td>1</td></tr><tr><td>2</td></tr></tbody></table><div id="pager"><input class="pagedisplay"><select class="pagesize"><option selected>2</option></select></div>',
  );
  await load(
    page,
    "jquery.js",
    "jquery.tablesorter.js",
    "jquery.tablesorter.widgets.js",
    "jquery.tablesorter.pager.js",
  );
  await page.evaluate(() => {
    $("#table")
      .tablesorter({ sortList: [[0, 0]], widgets: ["zebra"] })
      .tablesorterPager({ container: $("#pager"), size: 2 });
  });
  await expect
    .poll(() =>
      page.evaluate(() =>
        $("#table tbody tr:visible")
          .map((_, row) => row.textContent)
          .get(),
      ),
    )
    .toEqual(["1", "2"]);
  expect(await page.evaluate(() => $.tablesorter.version)).toBe("2.32.0");
  expect(await page.locator("#table tbody tr.even").count()).toBeGreaterThan(0);
});

test("D3 retains the browser global, scales and SVG rendering", async ({
  page,
}) => {
  await page.setContent("<svg></svg>");
  await load(page, "d3.js");
  const result = await page.evaluate(() => {
    const scale = d3.scaleLinear().domain([0, 10]).range([0, 100]);
    d3.select("svg")
      .append("circle")
      .attr("cx", scale(5))
      .attr("cy", 10)
      .attr("r", 4);
    return {
      version: d3.version,
      cx: document.querySelector("circle").getAttribute("cx"),
    };
  });
  expect(result).toEqual({ version: "7.9.2", cx: "50" });
});

async function loadMidwinter(page, file) {
  await page.addScriptTag({
    path: path.resolve(__dirname, "../../include/themes/midwinter/vendor", file),
  });
}

test("Midwinter hotkeys keeps the theme's key names in handler.key", async ({
  page,
}) => {
  await page.setContent('<input id="field" type="text">');
  await loadMidwinter(page, "hotkeys/hotkeys.js");
  await page.evaluate(() => {
    window.seen = [];
    hotkeys("SHIFT+c,c+t, SHIFT+g, ESC", (event, handler) => {
      window.seen.push(handler.key);
    });
  });
  await page.keyboard.press("Shift+KeyC");
  await page.keyboard.press("Shift+KeyG");
  await page.keyboard.press("Escape");
  await page.keyboard.down("KeyC");
  await page.keyboard.press("KeyT");
  await page.keyboard.up("KeyC");
  expect(await page.evaluate(() => window.seen)).toEqual([
    "SHIFT+c",
    "SHIFT+g",
    "ESC",
    "c+t",
  ]);
});

test("Midwinter hotkeys ignores typing in inputs and stops after unbind", async ({
  page,
}) => {
  await page.setContent('<input id="field" type="text">');
  await loadMidwinter(page, "hotkeys/hotkeys.js");
  await page.evaluate(() => {
    window.count = 0;
    hotkeys("SHIFT+k", () => window.count++);
  });
  await page.focus("#field");
  await page.keyboard.press("Shift+KeyK");
  expect(await page.inputValue("#field")).toBe("K");
  await page.evaluate(() => document.activeElement.blur());
  await page.keyboard.press("Shift+KeyK");
  await page.evaluate(() => hotkeys.unbind("SHIFT+k"));
  await page.keyboard.press("Shift+KeyK");
  expect(await page.evaluate(() => window.count)).toBe(1);
});

test("Midwinter UAParser identifies the client and tolerates unknown agents", async ({
  page,
}) => {
  await loadMidwinter(page, "ua-parser/ua-parser.js");
  const result = await page.evaluate(() => {
    const pick = (ua) => {
      const env = new UAParser(ua).getResult();
      return { browser: env.browser.name, os: env.os.name };
    };
    return {
      defaultsToNavigator: new UAParser().getResult().ua === navigator.userAgent,
      chrome: pick(
        "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36",
      ),
      firefox: pick(
        "Mozilla/5.0 (X11; Linux x86_64; rv:128.0) Gecko/20100101 Firefox/128.0",
      ),
      unknown: pick("not-a-browser"),
      // An empty string falls back to navigator.userAgent, as dialog_client relies on.
      emptyIsCurrent:
        JSON.stringify(pick("")) === JSON.stringify(pick(navigator.userAgent)),
      libVersion: UAParser.VERSION,
    };
  });
  expect(result).toEqual({
    defaultsToNavigator: true,
    chrome: { browser: "Chrome", os: "Windows" },
    firefox: { browser: "Firefox", os: "Linux" },
    unknown: { browser: undefined, os: undefined },
    emptyIsCurrent: true,
    libVersion: "1.0.41",
  });
});

test("jQuery Migrate keeps legacy helpers working in the production script order", async ({
  page,
}) => {
  // Take the order from html_common_header() so a dropped or misplaced
  // Migrate include fails here instead of in a plugin on jQuery 4.
  const html = fs.readFileSync(path.resolve(__dirname, "../../lib/html.php"), "utf8");
  const start = html.indexOf("function html_common_header(");
  const end = html.indexOf("\nfunction ", start + 1);
  expect(start).toBeGreaterThan(-1);
  expect(end).toBeGreaterThan(start);
  const header = html
    .slice(start, end)
    .replace(/\/\*[\s\S]*?\*\//g, "")
    .split("\n")
    .filter((line) => !/^\s*(\/\/|#)/.test(line))
    .join("\n");
  const needed = ["jquery.js", "jquery-migrate.js", "jquery-ui.js", "jquery.timepicker.js"];
  const order = [...header.matchAll(/get_md5_include_js\('include\/js\/([\w.-]+)'/g)]
    .map((match) => match[1])
    .filter((file) => needed.includes(file));
  await page.goto("about:blank");
  await page.setContent('<input id="when">');
  const errors = [];
  page.on("pageerror", (error) => errors.push(error.message));
  const warnings = [];
  page.on("console", (message) => {
    if (message.type() === "warning") warnings.push(message.text());
  });
  await load(page, ...order);
  const helpers = await page.evaluate(() =>
    ["isFunction", "isArray", "trim", "isNumeric"].map((name) => typeof $[name]),
  );
  await page.evaluate(() => $("#when").datetimepicker());
  await page.click("#when");
  expect(errors).toEqual([]);
  await expect(page.locator("#ui-datepicker-div")).toBeVisible();
  const recorded = await page.evaluate(() => ({
    muted: $.migrateMute,
    // Both patches weaken HTML and script handling, so they must stay off.
    selfClosedTags: $.migrateIsPatchEnabled("self-closed-tags"),
    jsonpPromotion: $.migrateIsPatchEnabled("jsonp-promotion"),
    trimmed: $.trim("  x  "),
    messages: $.migrateMessages.length,
  }));
  expect(helpers).toEqual(["function", "function", "function", "function"]);
  expect(recorded.muted).toBe(true);
  expect(recorded.selfClosedTags).toBe(false);
  expect(recorded.jsonpPromotion).toBe(false);
  expect(recorded.trimmed).toBe("x");
  expect(recorded.messages).toBeGreaterThan(0);
  expect(warnings.filter((text) => text.startsWith("JQMIGRATE"))).toEqual([]);
  expect(order).toEqual(needed);
});

test("the date picker runs on jQuery 4 without Migrate", async ({ page }) => {
  const errors = [];
  page.on("pageerror", (error) => errors.push(error.message));
  // Any helper removed in jQuery 4 throws here, because Migrate is not loaded.
  await load(page, "jquery.js", "jquery-ui.js", "jquery.timepicker.js");
  expect(await page.evaluate(() => [typeof $.trim, typeof $.isFunction])).toEqual([
    "undefined",
    "undefined",
  ]);
  await page.evaluate(() => {
    document.body.innerHTML = '<input id="when" value="  2026-03-04 05:06  ">';
    window.calls = [];
    const note = (name) => () => void window.calls.push(name);
    $("#when").datetimepicker({
      dateFormat: "yy-mm-dd",
      timeFormat: "HH:mm",
      controlType: "select",
      // The hour list trims its format, so the spaces must not reach a label.
      pickerTimeFormat: " HH : mm ",
      beforeShow: note("beforeShow"),
      afterInject: note("afterInject"),
      onChangeMonthYear: note("onChangeMonthYear"),
      onClose: note("onClose"),
    });
  });
  await page.click("#when");
  await expect(page.locator("#ui-datepicker-div")).toBeVisible();
  const hour = page.locator('.ui-timepicker-select[data-unit="hour"]');
  await expect(hour).toHaveValue("5");
  expect(await hour.locator("option").first().evaluate((option) => option.textContent)).toBe("00");
  await hour.selectOption("7");
  await page.click(".ui-datepicker-next");
  await page.click(".ui-datepicker-close");
  expect(errors).toEqual([]);
  await expect(page.locator("#when")).toHaveValue(/ 07:06$/);
  expect([...new Set(await page.evaluate(() => window.calls))].sort()).toEqual([
    "afterInject",
    "beforeShow",
    "onChangeMonthYear",
    "onClose",
  ]);
});

test("the date picker ignores callbacks that are not functions", async ({ page }) => {
  const errors = [];
  page.on("pageerror", (error) => errors.push(error.message));
  await load(page, "jquery.js", "jquery-ui.js", "jquery.timepicker.js");
  await page.evaluate(() => {
    document.body.innerHTML = '<input id="when">';
    $("#when").datetimepicker({ beforeShow: "x", afterInject: {}, onChangeMonthYear: 1, onClose: "x" });
  });
  await page.click("#when");
  await page.click(".ui-datepicker-next");
  await page.click(".ui-datepicker-close");
  expect(errors).toEqual([]);
});

test("graph zoom runs on jQuery 4 without Migrate", async ({ page }) => {
  const errors = [];
  page.on("pageerror", (error) => errors.push(error.message));
  await page.route("**/tests/e2e/*.html?*", (route) => route.fulfill({ body: "" }));
  // Any helper removed in jQuery 4 throws here, because Migrate is not loaded.
  await load(page, "jquery.js", "jquery-ui.js", "js.storage.js");
  const labels = fs
    .readFileSync(path.resolve(__dirname, "../../include/js/jquery.zoom.js"), "utf8")
    .match(/zoom_i18n_\w+/g);
  const now = 1_800_000_000;
  await page.clock.setFixedTime(now * 1000);
  await page.evaluate(
    ({ labels, now }) => {
      for (const label of labels) window[label] = label;
      Object.assign(window, { graph_start: 0, graph_end: 0, pageAction: "preview" });
      document.body.innerHTML =
        '<input id="date1"><input id="date2"><select id="predefined_timespan"><option value="0"></option></select>' +
        `<div><img id="graph_7" src="data:image/png;base64,AAAA" image_width="500" image_height="200"
          graph_top="10" graph_left="10" graph_width="400" graph_height="100"
          graph_start="${now - 3600}" graph_end="${now}"></div>`;
      // Zoom reads its saved settings back from a string, so the factor must become a number again.
      Storages.localStorage.set("cacti_zoom", "zoomMode=quick,zoomOutFactor=4,zoomOutPositioning=center");
    },
    { labels, now },
  );
  await load(page, "jquery.zoom.js");
  const result = await page.evaluate(() => {
    const seen = [];
    window.initializeGraphs = () => seen.push([window.graph_start, window.graph_end]);
    $("#graph_7").zoom({ inputfieldStartTime: "date1", inputfieldEndTime: "date2" }).trigger("mouseover");
    const label = $("span.zoomContextMenuAction__zoom_out").text();
    $("span.zoomContextMenuAction__zoom_out").trigger("click");
    return { label, seen };
  });
  expect(errors).toEqual([]);
  expect(result.label).toBe("zoom_i18n_zoom_out (zoom_i18n_zoom_4)");
  // Four times the hour shown, shifted back so the window ends now.
  expect(result.seen).toEqual([[now - 4 * 3600, now]]);
});
