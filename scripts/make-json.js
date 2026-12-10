#!/usr/bin/env node
/**
 * Writes the script translations, languages/*.json, from the .po files.
 *
 * `wp i18n make-json` alone gets two things wrong here, so a plain run undoes
 * the files we ship:
 *
 * - It writes a file for every .js file the .po names, src/ included. WordPress
 *   looks a script's translations up by the path of the file it enqueues, and
 *   src/ is only ever built into build/, never enqueued. A map of the other
 *   references limits it to those.
 * - WP-CLI 2.12 strips ".min.js" with an unescaped pattern, so a path ending in
 *   any character plus "min.js" loses it: assets/js/admin.js is written as
 *   assets/js/a.js, under that path's hash, where WordPress never looks. Each
 *   such file is renamed after the real path, and its "source" set to it.
 *
 * Run by `yarn update-lang-files`, after the .po files are updated.
 */

const { execFileSync } = require("child_process");
const crypto = require("crypto");
const fs = require("fs");
const os = require("os");
const path = require("path");

const root = path.resolve(__dirname, "..");
const languages = path.join(root, "languages");

const md5 = (value) => crypto.createHash("md5").update(value).digest("hex");

// "source" as PHP's json_encode() writes it, slashes escaped.
const jsonString = (value) => JSON.stringify(value).replace(/\//g, "\\/");

const poFiles = fs.readdirSync(languages).filter((file) => file.endsWith(".po"));

// Every enqueueable .js file a .po file references.
const scripts = new Set();
for (const file of poFiles) {
  const po = fs.readFileSync(path.join(languages, file), "utf8");
  for (const line of po.split("\n")) {
    if (!line.startsWith("#: ")) {
      continue;
    }
    for (const reference of line.slice(3).trim().split(/\s+/)) {
      const script = reference.replace(/:\d+$/, "");
      if (script.endsWith(".js") && !script.startsWith("src/")) {
        scripts.add(script);
      }
    }
  }
}

const map = path.join(fs.mkdtempSync(path.join(os.tmpdir(), "subscription-make-json-")), "map.json");
fs.writeFileSync(map, JSON.stringify(Object.fromEntries([...scripts].map((script) => [script, script]))));

// WP-CLI 2 removes the strings it extracts from the .po files unless told not
// to. WP-CLI 3 never removes them and rejects the flag, so it is passed only
// where the command still documents it.
const purges = execFileSync("wp", ["help", "i18n", "make-json"], { cwd: root, encoding: "utf8" }).includes("purge");

try {
  execFileSync("wp", ["i18n", "make-json", languages, ...(purges ? ["--no-purge"] : []), `--use-map=${map}`], {
    cwd: root,
    stdio: "inherit",
  });
} finally {
  fs.rmSync(path.dirname(map), { recursive: true, force: true });
}

for (const script of scripts) {
  const written = script.replace(/.min.js$/, ".js"); // WP-CLI's pattern, dot unescaped.
  const meant = script.replace(/\.min\.js$/, ".js");

  if (written === meant) {
    continue;
  }

  if (scripts.has(written)) {
    throw new Error(`${script} and ${written} would share one translation file.`);
  }

  for (const file of poFiles) {
    const base = path.basename(file, ".po");
    const from = path.join(languages, `${base}-${md5(written)}.json`);

    if (!fs.existsSync(from)) {
      continue;
    }

    const json = fs
      .readFileSync(from, "utf8")
      .replace(`"source":${jsonString(written)}`, `"source":${jsonString(meant)}`);

    fs.writeFileSync(path.join(languages, `${base}-${md5(meant)}.json`), json);
    fs.unlinkSync(from);
  }
}
