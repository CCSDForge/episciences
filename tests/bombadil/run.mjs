import { spawn } from "node:child_process";
import fs from "node:fs";
import path from "node:path";
import { createRequire } from "node:module";
import { fileURLToPath } from "node:url";

const require = createRequire(import.meta.url);
const __dirname = path.dirname(fileURLToPath(import.meta.url));
const repoRoot = path.resolve(__dirname, "../..");

const { baseURL, isManager } = require(
  path.join(repoRoot, "tests/e2e/helpers/app-url.js"),
);

const mode = process.env.MODE || "fuzz";
// Trace to shrink, by file name or by container path (/work/<file name>)
const traceName = path.basename(process.env.TRACE || "");
const role = process.env.ROLE || roleOfTrace(traceName) || "anonymous";
const profile = process.env.PROFILE || "default";
const duration = process.env.DURATION || (mode === "shrink" ? "45s" : "5m");
const runLimit = process.env.RUN_LIMIT || "60s";
const parallelism = process.env.PARALLELISM || "2";
const dockerMode = process.env.DOCKER_MODE || "compose";
const bombadilImage =
  process.env.BOMBADIL_IMAGE || "antithesishq/bombadil:0.9.0";
const infraDir = path.resolve(
  repoRoot,
  process.env.INFRA_DIR || "../episciences-infrastructure",
);
const infraCompose = path.join(infraDir, "infra-system/docker-compose.yml");
const outDir = path.resolve(repoRoot, process.env.OUT_DIR || "tmp/bombadil");
const outName =
  process.env.OUT_NAME ||
  (mode === "shrink"
    ? // Bombadil refuses to overwrite a trace
      `shrunk-${new Date().toISOString().replace(/\D/g, "").slice(0, 14)}.bin`
    : `out-${role}.bin`);
const extraArgs = (process.env.EXTRA_ARGS || "")
  .split(/\s+/)
  .filter(Boolean);

/** Role of a trace written under its default name: out-<role>-<run>.bin */
function roleOfTrace(name) {
  return /^out-([a-zA-Z]+)(?:-\d+)?\.bin$/.exec(name)?.[1];
}

const validRoles = new Set([
  "anonymous",
  "author",
  "reviewer",
  "editor",
  "guestEditor",
  "copyEditor",
  "secretary",
  "admin",
]);
if (!validRoles.has(role)) {
  console.error(
    `[bombadil] Invalid ROLE "${role}". Expected one of: ${Array.from(validRoles).join(", ")}.`,
  );
  process.exit(1);
}

const validProfiles = new Set(["default", "forms", "a11y"]);
if (!validProfiles.has(profile)) {
  console.error(
    `[bombadil] Invalid PROFILE "${profile}". Expected one of: ${Array.from(validProfiles).join(", ")}.`,
  );
  process.exit(1);
}

if (!["fuzz", "test", "shrink"].includes(mode)) {
  console.error(
    `[bombadil] Invalid MODE "${mode}". Expected "fuzz", "test" or "shrink".`,
  );
  process.exit(1);
}

if (mode === "shrink" && !fs.existsSync(path.join(outDir, traceName || "?"))) {
  console.error(
    `[bombadil] MODE=shrink needs TRACE=<file name of a trace in ${outDir}>.`,
  );
  process.exit(1);
}

if (profile === "forms" && process.env.DISPOSABLE_DB !== "1") {
  console.error(
    "[bombadil] PROFILE=forms saves injected values (accounts, journal settings, volumes...) that nothing restores.",
  );
  console.error(
    "[bombadil] Run it against a database you can throw away, and confirm with DISPOSABLE_DB=1.",
  );
  process.exit(1);
}

if (!/^[1-9][0-9]*$/.test(parallelism)) {
  console.error(
    `[bombadil] Invalid PARALLELISM "${parallelism}". Expected a positive integer.`,
  );
  process.exit(1);
}

if (dockerMode !== "compose" && dockerMode !== "direct") {
  console.error(
    `[bombadil] Invalid DOCKER_MODE "${dockerMode}". Expected "compose" or "direct".`,
  );
  process.exit(1);
}

if (dockerMode === "compose" && !fs.existsSync(infraCompose)) {
  console.error(
    `[bombadil] Infrastructure Compose file not found: ${infraCompose}`,
  );
  console.error(
    "[bombadil] Set INFRA_DIR=/path/to/episciences-infrastructure or DOCKER_MODE=direct and try again.",
  );
  process.exit(1);
}

function defaultOriginForRole() {
  if (role === "anonymous") {
    return baseURL;
  }
  if (role === "editor" || role === "secretary" || role === "admin") {
    return `${baseURL}administratepaper/list`;
  }
  return `${baseURL}user/dashboard`;
}

function defaultSpecForRole() {
  if (profile === "forms") {
    if (role === "anonymous") {
      return isManager ? "/specs/specs/manager-mode.ts" : "/specs/specs/anonymous.ts";
    }
    return isManager
      ? "/specs/specs/manager-forms-mutate.ts"
      : "/specs/specs/forms-mutate.ts";
  }

  if (profile === "a11y") {
    return role === "anonymous"
      ? "/specs/specs/anonymous-a11y-strict.ts"
      : "/specs/specs/a11y-strict.ts";
  }

  const specsByRole = {
    anonymous: isManager
      ? "/specs/specs/manager-mode.ts"
      : "/specs/specs/anonymous.ts",
    author: isManager
      ? "/specs/specs/manager-author-isolation.ts"
      : "/specs/specs/author-isolation.ts",
    reviewer: isManager
      ? "/specs/specs/manager-reviewer-isolation.ts"
      : "/specs/specs/reviewer-isolation.ts",
    guestEditor: isManager
      ? "/specs/specs/manager-guest-editor-isolation.ts"
      : "/specs/specs/guest-editor-isolation.ts",
    copyEditor: isManager
      ? "/specs/specs/manager-copy-editor-isolation.ts"
      : "/specs/specs/copy-editor-isolation.ts",
    secretary: isManager
      ? "/specs/specs/manager-secretary-isolation.ts"
      : "/specs/specs/secretary-isolation.ts",
    admin: isManager
      ? "/specs/specs/manager-admin.ts"
      : "/specs/specs/admin.ts",
    editor: isManager
      ? "/specs/specs/manager-authenticated.ts"
      : "/specs/specs/authenticated.ts",
  };
  return specsByRole[role];
}

const origin = process.env.ORIGIN || defaultOriginForRole();
const spec = process.env.SPEC || defaultSpecForRole();
const defaultChromiumArgs = origin.startsWith("http://")
  ? `--unsafely-treat-insecure-origin-as-secure=${new URL(origin).origin}`
  : "--ignore-certificate-errors";
const chromiumArgs =
  process.env.BOMBADIL_CHROMIUM_ARGS ?? defaultChromiumArgs;

function ensureWritableOutDir() {
  // The container runs as the host user, see hostUserArgs()
  fs.mkdirSync(outDir, { recursive: true });
}

function cleanStaleTraces() {
  const stem = outName.endsWith(".bin") ? outName.slice(0, -4) : outName;
  const isRunOfStem = (entry) =>
    entry.startsWith(`${stem}-`) &&
    /^\d+\.bin$/.test(entry.slice(stem.length + 1));
  for (const entry of fs.readdirSync(outDir)) {
    if (entry === outName || isRunOfStem(entry)) {
      fs.unlinkSync(path.join(outDir, entry));
    }
  }
}

/**
 * Runs the container as the host user, so that it can write in outDir whatever
 * the uid and gid (the image user is 999:1000). That user has no home in the image.
 */
function hostUserArgs() {
  if (typeof process.getuid !== "function") {
    return [];
  }
  return [
    "--user",
    `${process.getuid()}:${process.getgid()}`,
    "-e",
    "HOME=/tmp",
  ];
}

async function getSessionCookies() {
  const { chromium } = require(
    path.join(repoRoot, "node_modules/@playwright/test"),
  );
  const { loginAndSaveSession } = require(
    path.join(repoRoot, "tests/e2e/helpers/login.js"),
  );

  const sessionFile = path.join(outDir, `.session-${role}-${process.pid}.json`);
  const defaultExec = chromium.executablePath();
  const executablePath =
    fs.existsSync(defaultExec)
      ? undefined
      : fs.existsSync("/bin/chromium")
        ? "/bin/chromium"
        : undefined;

  const browser = await chromium.launch({ headless: true, executablePath });
  try {
    await loginAndSaveSession(browser, baseURL, role, sessionFile);
    const state = JSON.parse(fs.readFileSync(sessionFile, "utf8"));
    const targetHost = new URL(baseURL).hostname;
    const cookies = (state.cookies || []).filter((c) => {
      const domain = (c.domain || "").replace(/^\./, "");
      return domain === targetHost && Boolean(c.value);
    });
    if (cookies.length === 0) {
      throw new Error(
        `No session cookies found for host "${targetHost}" after login for role "${role}"`,
      );
    }
    return cookies.map((c) => {
      const domain = (c.domain || targetHost).replace(/^\./, "");
      const cookiePath = c.path || "/";
      const attrs = [
        `${c.name}=${c.value}`,
        `Domain=${domain}`,
        `Path=${cookiePath}`,
        ...(c.secure ? ["Secure"] : []),
        ...(c.httpOnly ? ["HttpOnly"] : []),
      ];
      return { name: c.name, header: attrs.join("; ") };
    });
  } finally {
    await browser.close();
    if (fs.existsSync(sessionFile)) {
      fs.unlinkSync(sessionFile);
    }
  }
}

async function main() {
  ensureWritableOutDir();

  const cookieArgs = [];
  if (role !== "anonymous") {
    const cookies = await getSessionCookies();
    console.log(
      `[bombadil] Authenticated as "${role}" (cookies: ${cookies.map((c) => c.name).join(", ")}).`,
    );
    for (const c of cookies) {
      cookieArgs.push("--cookie", c.header);
    }
  }

  // After the login: a failed login keeps the traces of the previous campaign
  if (mode !== "shrink") {
    cleanStaleTraces();
  }

  const timeArgs =
    mode === "fuzz"
      ? [
          "--time-limit-fuzz",
          duration,
          "--time-limit-run",
          runLimit,
          "--parallelism",
          parallelism,
        ]
      : ["--time-limit", duration];

  const shrinkArgs =
    mode === "shrink"
      ? [
          "--trace",
          `/work/${traceName}`,
          ...(process.env.PROPERTY ? ["--property", process.env.PROPERTY] : []),
        ]
      : [];

  const bombadilArgs = [
    "browser",
    mode,
    "--headless",
    "--no-sandbox",
    ...timeArgs,
    ...cookieArgs,
    ...shrinkArgs,
    "--output-path",
    `/work/${outName}`,
    ...extraArgs,
    origin,
    spec,
  ];

  const wrapperScript = [
    "mkdir -p /tmp/bombadil-bin",
    'printf \'#!/bin/sh\\nexec /bin/chromium %s "$@"\\n\' "$BOMBADIL_CHROMIUM_ARGS" > /tmp/bombadil-bin/chromium',
    "chmod +x /tmp/bombadil-bin/chromium",
    "export CHROME=/tmp/bombadil-bin/chromium",
    'export PATH="/tmp/bombadil-bin:$PATH"',
    'exec bombadil "$@"',
  ].join("\n");

  const dockerArgs =
    dockerMode === "direct"
      ? [
          "run",
          "--rm",
          "--init",
          "--network=host",
          "--shm-size=2g",
          ...hostUserArgs(),
          "-e",
          `BOMBADIL_CHROMIUM_ARGS=${chromiumArgs}`,
          "-v",
          `${outDir}:/work`,
          "-v",
          `${__dirname}:/specs:ro`,
          "-w",
          "/work",
          "--entrypoint",
          "/bin/sh",
          bombadilImage,
          "-c",
          wrapperScript,
          "--",
          ...bombadilArgs,
        ]
      : [
          "compose",
          "-f",
          infraCompose,
          "--profile",
          "bombadil",
          "run",
          "--rm",
          ...hostUserArgs(),
          "bombadil",
          ...bombadilArgs,
        ];

  console.log(
    `[bombadil] docker=${dockerMode} mode=${mode} profile=${profile} role=${role} origin=${origin} spec=${spec} duration=${duration}${mode === "fuzz" ? ` runLimit=${runLimit} parallelism=${parallelism}` : ""}`,
  );

  const child = spawn("docker", dockerArgs, {
    stdio: "inherit",
    env: {
      ...process.env,
      BOMBADIL_WORKDIR: outDir,
      BOMBADIL_SPECS_DIR: __dirname,
      BOMBADIL_CHROMIUM_ARGS: chromiumArgs,
    },
  });

  const code = await new Promise((resolve, reject) => {
    child.on("error", reject);
    child.on("exit", (exitCode) => resolve(exitCode ?? 1));
  });

  if (mode !== "shrink" && (code === 0 || code === 2)) {
    const sampleTrace =
      mode === "fuzz"
        ? `/work/${outName.replace(/\.bin$/, "")}-0.bin`
        : `/work/${outName}`;
    console.log(
      `[bombadil] Finished with exit code ${code} (${code === 0 ? "no violation" : "property violation detected"}).`,
    );
    console.log(
      `[bombadil] Inspect with: make test-bombadil-inspect TRACE=${sampleTrace}`,
    );
  }

  process.exit(code);
}

main().catch((err) => {
  console.error(`[bombadil] FAILED:`, err.message);
  process.exit(1);
});
