'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(
  path.join(__dirname, '..', '..', 'public', 'js', 'mailblast_send.js'),
  'utf8'
);

class FormDataMock {
  constructor() {
    this.entries = [];
  }

  append(name, value) {
    this.entries.push([name, value]);
  }

  valuesFor(name) {
    return this.entries.filter(([key]) => key === name).map(([, value]) => value);
  }
}

function createElement() {
  const element = {
    className: '',
    textContent: '',
    value: '',
    innerHTML: '',
    style: { display: '', setProperty() {}, removeProperty() {} },
    classList: { add() {}, remove() {}, toggle() {} },
    addEventListener() {},
    appendChild() {},
    removeChild() {},
    setAttribute() {},
    scrollIntoView() {},
    querySelector() { return null; },
    querySelectorAll() { return []; },
    parentNode: null,
  };

  element.remove = function() {
    if (this.parentNode) this.parentNode.removeChild(this);
  };

  return element;
}

async function verifyTestSend(initialToken, rotatedToken, { rejectPost = false } = {}) {
  let clickHandler = null;
  const requests = [];
  const resultBanners = [];
  const timeoutCallbacks = [];
  const subject = {
    value: 'Mail Blast regression test',
    addEventListener() {},
  };
  const body = { value: 'Test message body' };
  const footer = { value: 'Test footer' };
  const tokenInput = initialToken ? { value: initialToken } : null;
  const button = {
    disabled: false,
    innerHTML: 'Send test',
    addEventListener(eventName, handler) {
      if (eventName === 'click') clickHandler = handler;
    },
    insertAdjacentElement(_position, element) {
      const parent = {
        removeChild(child) {
          if (child.parentNode === parent) child.parentNode = null;
          child.detached = true;
        },
      };
      element.parentNode = parent;
      resultBanners.push(element);
    },
  };
  const pageRoot = {
    dataset: {
      mbConfig: JSON.stringify({
        formAction: '/plugins/mailblast/send',
        i18n: { sending: 'Sending…' },
      }),
    },
  };

  const document = {
    body: createElement(),
    getElementById(id) {
      if (id === 'mb-send-page') return pageRoot;
      if (id === 'mb_sendTest') return button;
      if (id === 'mb_subject') return subject;
      return null;
    },
    querySelector(selector) {
      if (selector === 'input[name="_glpi_csrf_token"]') return tokenInput;
      if (selector === 'textarea[name="body"]') return body;
      if (selector === 'textarea[name="footer"]') return footer;
      return null;
    },
    querySelectorAll(selector) {
      if (selector === '.mb-test-result') {
        return resultBanners.filter(element => element.parentNode !== null);
      }
      return [];
    },
    createElement,
    execCommand() { return false; },
  };

  const window = {};
  window.document = document;
  const context = {
    window,
    document,
    console: { error() {}, warn() {}, log() {} },
    FormData: FormDataMock,
    fetch(url, options = {}) {
      requests.push({ url, options });
      if (options.method === 'POST') {
        if (rejectPost) return Promise.reject(new Error('offline'));
        const response = { ok: true };
        if (rotatedToken) response.csrf = rotatedToken;
        return Promise.resolve({ json: () => Promise.resolve(response) });
      }
      return Promise.resolve({ json: () => Promise.resolve({ ok: true, count: 1 }) });
    },
    setTimeout(callback, delay) {
      timeoutCallbacks.push({ callback, delay });
      return timeoutCallbacks.length;
    },
    setInterval() { return 1; },
    clearInterval() {},
    confirm() { return true; },
    alert() {},
  };

  vm.runInNewContext(source, context, { filename: 'mailblast_send.js', timeout: 1000 });
  assert.equal(typeof clickHandler, 'function', 'Test send click handler must initialize');

  function assertResultBannerRemovedByTimeout() {
    const banner = resultBanners[resultBanners.length - 1];
    assert.ok(banner, 'Test send must display a result banner');
    assert.ok(banner.parentNode, 'Result banner must be attached before its timeout');

    const timer = timeoutCallbacks.pop();
    assert.ok(timer, 'Result banner removal timeout must be registered');
    assert.equal(timer.delay, 8000, 'Result banner must use the configured eight-second lifetime');
    timer.callback();

    assert.equal(banner.parentNode, null, 'Result banner must be detached when its timeout fires');
    assert.equal(banner.detached, true, 'Result banner parent must remove the banner');
  }

  clickHandler.call(button);
  await new Promise(resolve => setTimeout(resolve, 0));

  const post = requests.find(request => request.options.method === 'POST');
  assert.ok(post, 'Test send must issue a POST request');
  assert.equal(post.options.body.valuesFor('action')[0], 'test_send');
  assert.equal(post.options.body.valuesFor('subject')[0], subject.value);
  assert.equal(button.disabled, false, 'Test send button must be re-enabled');
  assert.equal(button.innerHTML, 'Send test', 'Test send button label must be restored');

  const sentTokens = post.options.body.valuesFor('_glpi_csrf_token');
  if (initialToken) {
    assert.deepEqual(sentTokens, [initialToken], 'GLPI 11 must send exactly one legacy token');
  } else {
    assert.deepEqual(sentTokens, [], 'GLPI 12/13 must not send a legacy token');
  }

  if (rejectPost) {
    const banner = resultBanners[resultBanners.length - 1];
    assert.ok(banner, 'A rejected Test send must display a result banner');
    assert.match(banner.className, /alert-danger/, 'A rejected Test send must display an error banner');
    assert.equal(banner.textContent, 'Network error: offline', 'A rejected Test send must expose the network error');
    assert.equal(button.disabled, false, 'Test send button must be re-enabled after a network error');
    assert.equal(button.innerHTML, 'Send test', 'Test send button label must be restored after a network error');
    assertResultBannerRemovedByTimeout();
    return;
  }

  if (tokenInput && rotatedToken) {
    assert.equal(tokenInput.value, rotatedToken, 'A returned legacy token must refresh the form field');
  }
  assertResultBannerRemovedByTimeout();

  // A second send must use the token returned by the first response, not the
  // token that was present when the page initialized.
  clickHandler.call(button);
  await new Promise(resolve => setTimeout(resolve, 0));

  const posts = requests.filter(request => request.options.method === 'POST');
  assert.equal(posts.length, 2, 'A second Test send must issue another POST');
  const secondSentTokens = posts[1].options.body.valuesFor('_glpi_csrf_token');
  if (initialToken) {
    assert.deepEqual(secondSentTokens, [rotatedToken], 'The second GLPI 11 send must use the rotated legacy token');
  } else {
    assert.deepEqual(secondSentTokens, [], 'The second GLPI 12/13 send must not send a legacy token');
  }
  assert.equal(button.disabled, false, 'Test send button must be re-enabled after the second request');
  assert.equal(button.innerHTML, 'Send test', 'Test send button label must be restored after the second request');
  assertResultBannerRemovedByTimeout();
}

(async () => {
  await verifyTestSend('glpi11-initial-token', 'glpi11-rotated-token');
  await verifyTestSend('', '');
  await verifyTestSend('glpi11-initial-token', '', { rejectPost: true });
  process.stdout.write('Mail Blast Test send covers CSRF rotation, result cleanup, network errors, and GLPI 11/12/13 token behavior.\n');
})().catch(error => {
  process.stderr.write(String(error.stack || error) + '\n');
  process.exitCode = 1;
});
