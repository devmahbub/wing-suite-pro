#!/usr/bin/env node
/**
 * Release build: node bin/build.js [--out <dir>] [--no-zip]
 *
 * Copies the plugin into a staging folder without the files listed in
 * .distignore, adds a minified `.min` sibling for every front-end script and
 * stylesheet of the modules (modules/<module>/public/js and public/css), and zips
 * the folder as <slug>.zip.
 *
 * Why a build at all: the repository keeps only readable sources and has no
 * build step for development. The release zip carries the sources and the
 * minified copies, and Wing_Suite_Pro_Helper::asset() serves a `.min` file whenever one
 * exists and SCRIPT_DEBUG is off. A development copy has no `.min` files, so it
 * always runs the sources. The two inline scripts of Dark
 * Mode Pro are read by PHP from their source files and are not minified.
 *
 * Needs the dev dependencies once: npm install (terser, clean-css).
 */
'use strict';

const fs = require('fs');
const path = require('path');
const os = require('os');
const { execFileSync } = require('child_process');

const root = path.resolve(__dirname, '..');
const slug = path.basename(root);
const args = process.argv.slice(2);
const outDir = path.resolve(args.includes('--out') ? args[args.indexOf('--out') + 1] : path.join(root, '..', 'dist'));
const zip = !args.includes('--no-zip');

// Files the build must not minify: served or read by PHP under their own name.
const KEEP_AS_IS = new Set(['modules/dark-mode/public/js/dm-pro-head.js','modules/dark-mode/public/js/dm-pro-schedule.js']);
const MINIFY_DIRS = ['modules/dark-mode/public/js', 'modules/dark-mode/public/css', 'modules/ajax-search/public/js', 'modules/ajax-search/public/css'];

/* .distignore ------------------------------------------------------------- */

function readIgnore() {
	const file = path.join(root, '.distignore');
	if (!fs.existsSync(file)) {
		return [];
	}
	return fs.readFileSync(file, 'utf8').split(/\r?\n/)
		.map((l) => l.trim())
		.filter((l) => l && !l.startsWith('#'))
		.map((pattern) => {
			const anchored = pattern.startsWith('/');
			const p = pattern.replace(/^\//, '').replace(/\/$/, '');
			const re = p.split('**').map((part) => part
				.replace(/[.+^${}()|[\]\\]/g, '\\$&')
				.replace(/\*/g, '[^/]*')
				.replace(/\?/g, '[^/]')).join('.*');
			// A pattern matches the path itself and everything below it; one without
			// a slash matches at any depth (as in .gitignore).
			return new RegExp('^' + (anchored || p.includes('/') ? '' : '(?:.*/)?') + re + '(?:/.*)?$');
		});
}

const ignore = readIgnore();
const ignored = (rel) => ignore.some((re) => re.test(rel));

/* Copy -------------------------------------------------------------------- */

function copyTree(src, dest, rel) {
	for (const entry of fs.readdirSync(src, { withFileTypes: true })) {
		const r = rel ? rel + '/' + entry.name : entry.name;
		if (entry.name === '.git' || ignored(r)) {
			continue;
		}
		const from = path.join(src, entry.name);
		const to = path.join(dest, entry.name);
		if (entry.isDirectory()) {
			fs.mkdirSync(to, { recursive: true });
			copyTree(from, to, r);
		} else if (entry.isFile()) {
			fs.copyFileSync(from, to);
		}
	}
}

/* Minify ------------------------------------------------------------------ */

async function minify(stage) {
	let terser;
	let CleanCSS;
	try {
		terser = require('terser');
		CleanCSS = require('clean-css');
	} catch (e) {
		console.error('Run "npm install" first (terser and clean-css are dev dependencies).');
		process.exit(1);
	}
	let count = 0;
	for (const dir of MINIFY_DIRS) {
		const abs = path.join(stage, dir);
		if (!fs.existsSync(abs)) {
			continue;
		}
		for (const name of fs.readdirSync(abs)) {
			const rel = dir + '/' + name;
			const m = name.match(/^(.*)\.(js|css)$/);
			if (!m || /\.min\.(js|css)$/.test(name) || KEEP_AS_IS.has(rel)) {
				continue;
			}
			const target = path.join(abs, m[1] + '.min.' + m[2]);
			if (fs.existsSync(target)) {
				continue; // a vendored library ships its own
			}
			const code = fs.readFileSync(path.join(abs, name), 'utf8');
			let out;
			if (m[2] === 'js') {
				const result = await terser.minify(code, { ecma: 2020, compress: true, mangle: true, format: { comments: false } });
				out = result.code;
			} else {
				const result = new CleanCSS({ level: 1 }).minify(code);
				if (result.errors.length) {
					throw new Error(rel + ': ' + result.errors.join('; '));
				}
				out = result.styles;
			}
			fs.writeFileSync(target, out);
			count++;
		}
	}
	return count;
}

/* Main -------------------------------------------------------------------- */

(async function main() {
	const stageRoot = fs.mkdtempSync(path.join(os.tmpdir(), slug + '-build-'));
	const stage = path.join(stageRoot, slug);
	fs.mkdirSync(stage, { recursive: true });

	copyTree(root, stage, '');
	const minified = await minify(stage);

	fs.mkdirSync(outDir, { recursive: true });
	if (zip) {
		const file = path.join(outDir, slug + '.zip');
		if (fs.existsSync(file)) {
			fs.unlinkSync(file);
		}
		// bsdtar (Windows 10+, macOS) writes a zip with -a; elsewhere fall back to zip.
		try {
			// On Windows call the system bsdtar by path: a GNU tar earlier on PATH (Git
			// Bash) reads "C:" as a remote host and cannot write zip.
			const tar = process.platform === 'win32' ? path.join(process.env.SystemRoot || 'C:\\Windows', 'System32', 'tar.exe') : 'tar';
			execFileSync(tar, ['-a', '-c', '-f', file, '-C', stageRoot, slug], { stdio: 'inherit' });
		} catch (e) {
			execFileSync('zip', ['-rq', file, slug], { cwd: stageRoot, stdio: 'inherit' });
		}
		console.log('Built ' + file + ' (' + minified + ' minified assets).');
	} else {
		const dest = path.join(outDir, slug);
		fs.rmSync(dest, { recursive: true, force: true });
		fs.cpSync(stage, dest, { recursive: true });
		console.log('Built ' + dest + ' (' + minified + ' minified assets).');
	}
	fs.rmSync(stageRoot, { recursive: true, force: true });
}());
