#!/usr/bin/env node
/**
 * Patch-bump the app version and keep every version surface in sync.
 *
 * Usage:
 *   node scripts/bump-version.mjs           # increment patch
 *   node scripts/bump-version.mjs --sync    # rewrite files from VERSION without incrementing
 *   node scripts/bump-version.mjs --set 3.8.0
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const versionFile = path.join(root, 'VERSION');

function todayStamp() {
  const now = new Date();
  const y = now.getUTCFullYear();
  const m = String(now.getUTCMonth() + 1).padStart(2, '0');
  const d = String(now.getUTCDate()).padStart(2, '0');
  return {
    iso: `${y}-${m}-${d}`,
    dotted: `${y}.${m}.${d}`,
  };
}

function parseVersion(raw) {
  const match = String(raw || '').trim().match(/^(\d+)\.(\d+)\.(\d+)/);
  if (!match) {
    throw new Error(`Invalid version: ${raw}`);
  }
  return {
    major: Number(match[1]),
    minor: Number(match[2]),
    patch: Number(match[3]),
    text: `${match[1]}.${match[2]}.${match[3]}`,
  };
}

function readCurrent() {
  if (fs.existsSync(versionFile)) {
    const lines = fs.readFileSync(versionFile, 'utf8').split(/\r?\n/).map((l) => l.trim()).filter(Boolean);
    return parseVersion(lines[0] || '0.0.0');
  }
  const pkg = JSON.parse(fs.readFileSync(path.join(root, 'frontend', 'package.json'), 'utf8'));
  return parseVersion(pkg.version || '0.0.0');
}

function replaceInFile(relPath, replacer) {
  const abs = path.join(root, relPath);
  if (!fs.existsSync(abs)) {
    return false;
  }
  const before = fs.readFileSync(abs, 'utf8');
  const after = replacer(before);
  if (after !== before) {
    fs.writeFileSync(abs, after);
  }
  return true;
}

function syncFiles(version, buildIso, buildDotted) {
  fs.writeFileSync(versionFile, `${version}\n${buildIso}\n`);

  replaceInFile('frontend/package.json', (src) => src.replace(/"version":\s*"[0-9]+\.[0-9]+\.[0-9]+"/, `"version": "${version}"`));
  replaceInFile('frontend/package-lock.json', (src) => {
    let next = src.replace(/"version":\s*"[0-9]+\.[0-9]+\.[0-9]+"/, `"version": "${version}"`);
    next = next.replace(
      /("packages":\s*\{\s*"":\s*\{\s*"name":\s*"trading-bot-dashboard-react",\s*"version":\s*")[0-9]+\.[0-9]+\.[0-9]+(")/,
      `$1${version}$2`
    );
    return next;
  });

  const replacements = [
    ['public/api.php', (src) => src
      .replace(/\$payload\['meta'\]\['version'\] = '[0-9]+\.[0-9]+\.[0-9]+';/, `$payload['meta']['version'] = '${version}';`)
      .replace(/\$payload\['meta'\]\['build_date'\] = '[0-9]{4}-[0-9]{2}-[0-9]{2}';/, `$payload['meta']['build_date'] = '${buildIso}';`)
      .replace(/'version' => '[0-9]+\.[0-9]+\.[0-9]+-react'/g, `'version' => '${version}-react'`)
      .replace(/'build' => '[0-9]{4}\.[0-9]{2}\.[0-9]{2}'/, `'build' => '${buildDotted}'`)],
    ['frontend/src/services/api.js', (src) => src
      .replace(/version: '[0-9]+\.[0-9]+\.[0-9]+-react'/, `version: '${version}-react'`)
      .replace(/build: '[0-9]{4}\.[0-9]{2}\.[0-9]{2}'/, `build: '${buildDotted}'`)],
    ['frontend/src/components/VersionModal.jsx', (src) => src
      .replace(/versionData\?\.version \|\| '[0-9]+\.[0-9]+\.[0-9]+-react'/, `versionData?.version || '${version}-react'`)
      .replace(/versionData\?\.build \|\| '[0-9]{4}\.[0-9]{2}\.[0-9]{2}'/, `versionData?.build || '${buildDotted}'`)],
    ['frontend/src/components/Navbar.jsx', (src) => src
      .replace(/: '[0-9]+\.[0-9]+\.[0-9]+'\);/, `: '${version}');`)],
    ['frontend/src/App.jsx', (src) => src
      .replace(/version="[0-9]+\.[0-9]+\.[0-9]+"/, `version="${version}"`)],
    ['frontend/src/components/AppLockScreen.jsx', (src) => src
      .replace(/version = '[0-9]+\.[0-9]+\.[0-9]+'/, `version = '${version}'`)],
    ['public/assets/terminal-app.js', (src) => src
      .replace(/const APP_VERSION = "[0-9]+\.[0-9]+\.[0-9]+-react";/, `const APP_VERSION = "${version}-react";`)
      .replace(/version: "[0-9]+\.[0-9]+\.[0-9]+"/, `version: "${version}"`)],
  ];

  for (const [file, fn] of replacements) {
    replaceInFile(file, fn);
  }
}

const args = process.argv.slice(2);
const current = readCurrent();
let next = current;
if (args[0] === '--set' && args[1]) {
  next = parseVersion(args[1]);
} else if (args[0] !== '--sync') {
  next = parseVersion(`${current.major}.${current.minor}.${current.patch + 1}`);
}

const stamp = todayStamp();
syncFiles(next.text, stamp.iso, stamp.dotted);
process.stdout.write(`${current.text} -> ${next.text} (${stamp.iso})\n`);
