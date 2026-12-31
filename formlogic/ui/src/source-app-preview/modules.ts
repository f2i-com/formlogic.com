// Runs an app that ships as TypeScript or JSX source, for the marketplace preview.
//
// Installed apps are compiled by SoftN. The preview serves an app's own files to a locked-down frame, and a
// browser cannot run .tsx, so such an app was a blank page there. This compiles each file as it is first
// imported and links them the way a bundler would.
import { transform } from 'sucrase';

export interface SourceApp {
  /** Scripts the page names, in order. */
  entries: string[];
  /** The app's own scripts and JSON, by path from the app's root. */
  files: Record<string, string>;
}

type Exports = Record<string, unknown>;
type Require = (specifier: string) => unknown;

export interface Host {
  /** Packages an app may import, by name. */
  packages: Record<string, unknown>;
  /** Evaluate `code` as the body of a function taking (require, module, exports). */
  evaluate: (code: string, path: string) => (require: Require, module: { exports: unknown }, exports: unknown) => void;
  addStylesheet: (path: string) => void;
  assetUrl: (path: string) => string;
}

const SCRIPT = /\.[mc]?[jt]sx?$/;
const ENDINGS = ['.tsx', '.ts', '.jsx', '.js', '.mjs', '.json', '/index.tsx', '/index.ts', '/index.jsx', '/index.js'];

/** The file an import means: as written, with an ending added, or TypeScript imported by its built name. */
export function resolveImport(specifier: string, importer: string, files: Record<string, string>): string {
  const parts = specifier.startsWith('/') ? [] : importer.split('/').slice(0, -1);
  for (const part of specifier.replace(/[?#].*$/, '').split('/')) {
    if (part === '..') parts.pop();
    else if (part && part !== '.') parts.push(part);
  }
  const path = parts.join('/');
  const source = path.replace(/\.([mc]?)jsx?$/, '');
  const candidates = [path, ...ENDINGS.map(ending => path + ending), ...(source === path ? [] : [`${source}.tsx`, `${source}.ts`])];
  return candidates.find(candidate => Object.hasOwn(files, candidate)) ?? path;
}

/**
 * A module's functions exist before any of it runs, so two files that import each other can use one another's
 * while loading. Compiled exports are set where they stand in the file; this sets the functions first.
 */
function functionsFirst(source: string, code: string): string {
  const declared = new Set([...source.matchAll(/^(?:export\s+(?:default\s+)?)?(?:async\s+)?function\s*\*?\s*([\w$]+)/gm)].map(match => match[1]));
  return [...code.matchAll(/\bexports\.([\w$]+) = ([\w$]+);/g)]
    .filter(match => declared.has(match[2]))
    .map(match => `try{exports.${match[1]}=${match[2]}}catch{}`).join(';');
}

export function runSourceApp(app: SourceApp, host: Host): void {
  const modules = new Map<string, { exports: unknown }>();

  const load = (path: string): unknown => {
    const known = modules.get(path);
    // An import cycle sees what the other file has exported so far, as it would in any bundle.
    if (known) return known.exports;
    const module: { exports: unknown } = { exports: {} as Exports };
    modules.set(path, module);
    const source = Object.hasOwn(app.files, path) ? app.files[path] : undefined;
    if (path.endsWith('.css')) {
      host.addStylesheet(path);
    } else if (source === undefined) {
      if (SCRIPT.test(path) || !/\.\w+$/.test(path)) throw new Error(`This app imports ${path}, which it does not include.`);
      module.exports = { __esModule: true, default: host.assetUrl(path) };
    } else if (path.endsWith('.json')) {
      module.exports = { __esModule: true, default: JSON.parse(source) };
    } else {
      const { code } = transform(source, {
        transforms: ['typescript', 'jsx', 'imports'], jsxRuntime: 'automatic', production: true, filePath: path,
      });
      host.evaluate(`"use strict";${functionsFirst(source, code)};${code}`, path)(specifier => {
        if (Object.hasOwn(host.packages, specifier)) return host.packages[specifier];
        if (!/^[./]/.test(specifier)) throw new Error(`${path} imports ${specifier}, which this preview does not have.`);
        return load(resolveImport(specifier, path, app.files));
      }, module, module.exports);
    }
    return module.exports;
  };

  for (const entry of app.entries) load(entry);
}
