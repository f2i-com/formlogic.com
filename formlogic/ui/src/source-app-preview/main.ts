// The script MarketplaceSandboxService puts in a preview whose app ships as source (see modules.ts).
// Built on its own by scripts/build-source-app-preview.mjs; it is no part of the site's bundle.
import * as React from 'react';
import * as ReactDOM from 'react-dom';
import * as ReactDOMClient from 'react-dom/client';
import * as JsxRuntime from 'react/jsx-runtime';
import { runSourceApp, type Host, type SourceApp } from './modules';

type Compiled = ReturnType<Host['evaluate']>;
const holder = window as unknown as { __flSourceModule?: Compiled };

// The page has already pointed fetch at this visitor's own copy of the app's server.
const api = { fetch: window.fetch.bind(window) };

runSourceApp(JSON.parse(document.getElementById('fl-source-app')!.textContent!) as SourceApp, {
  packages: {
    react: React,
    'react-dom': ReactDOM,
    'react-dom/client': ReactDOMClient,
    'react/jsx-runtime': JsxRuntime,
    'react/jsx-dev-runtime': JsxRuntime,
    'softn:api': { __esModule: true, api, default: api },
  },
  // The frame's policy allows inline scripts and no eval, so the code goes in as one.
  evaluate(code, path) {
    delete holder.__flSourceModule;
    const script = document.createElement('script');
    script.textContent = `window.__flSourceModule=function(require,module,exports){${code}\n};\n//# sourceURL=${path}`;
    document.head.append(script);
    script.remove();
    const compiled = holder.__flSourceModule;
    delete holder.__flSourceModule;
    if (!compiled) throw new Error(`${path} could not be compiled.`);
    return compiled;
  },
  addStylesheet(path) {
    const link = document.createElement('link');
    link.rel = 'stylesheet';
    link.href = path;
    document.head.append(link);
  },
  assetUrl: path => new URL(path, document.baseURI).href,
});
