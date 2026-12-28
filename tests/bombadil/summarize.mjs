import { spawn } from "node:child_process";
import fs from "node:fs";
import path from "node:path";
import readline from "node:readline";
import { fileURLToPath } from "node:url";
import violationItemsModule from "./violation-items.cjs";

const { violationItems } = violationItemsModule;

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const repoRoot = path.resolve(__dirname, "../..");

const outDir = path.resolve(repoRoot, process.env.OUT_DIR || "tmp/bombadil");
const dockerMode = process.env.DOCKER_MODE || "compose";
const bombadilImage =
  process.env.BOMBADIL_IMAGE || "antithesishq/bombadil:0.9.0";
const infraDir = path.resolve(
  repoRoot,
  process.env.INFRA_DIR || "../episciences-infrastructure",
);
const infraCompose = path.join(infraDir, "infra-system/docker-compose.yml");

const MAX_LISTED_ITEMS = 30;

const detailSnapshotKeys = [
  "phpFatalOrWarningSnippet",
  "phpDeprecationSnippet",
  "duplicateForwardUrl",
  "brokenImages",
  "serverErrorSubresources",
  "brokenSameOriginSubresources",
  "pathnameOutsidePrefix",
  "doublePrefixIssues",
  "unprefixedInternalLinks",
  "unprefixedInternalForms",
  "legacyHostLinks",
  "missingCsrfForms",
  "reflectedXssSignals",
  "injectedProbeElements",
  "aclHttpViolation",
  "hasVisibleLoader",
  "hasOrphanBackdrop",
  "htmlLang",
  "restrictedRouteViolation",
  "hiddenUsernameLeak",
  "adminAccessCheck",
  "reviewerLeak",
  "consoleErrors",
  "uncaughtExceptions",
  "currentPathname",
  "pageTitle",
];

if (dockerMode !== "compose" && dockerMode !== "direct") {
  console.error(
    `[bombadil-summary] Invalid DOCKER_MODE "${dockerMode}". Expected "compose" or "direct".`,
  );
  process.exit(1);
}

if (!fs.existsSync(outDir)) {
  console.error(`[bombadil-summary] Output directory not found: ${outDir}`);
  process.exit(1);
}

/**
 * Campaign of a trace: the role for out-<role>-<run>.bin, the base name for a
 * trace written with OUT_NAME. Shrunk traces are copies, they have none.
 */
function campaignOf(file) {
  if (file.startsWith("shrunk")) {
    return null;
  }
  return file.replace(/^out-/, "").replace(/(?:-\d+)?\.bin$/, "");
}

function detectRoles(files) {
  const envRoles = (process.env.ROLES || "")
    .split(",")
    .map((r) => r.trim())
    .filter(Boolean);
  if (envRoles.length > 0) {
    return envRoles;
  }
  return Array.from(new Set(files.map(campaignOf).filter(Boolean))).sort();
}

function traceArgs(fileName) {
  if (dockerMode === "direct") {
    return [
      "run",
      "--rm",
      "-v",
      `${outDir}:/work:ro`,
      "-w",
      "/work",
      bombadilImage,
      "trace",
      "--json",
      `/work/${fileName}`,
    ];
  }
  return [
    "compose",
    "-f",
    infraCompose,
    "--profile",
    "bombadil",
    "run",
    "--rm",
    "-T",
    "bombadil",
    "trace",
    "--json",
    `/work/${fileName}`,
  ];
}

function filesForRole(allFiles, role) {
  return allFiles.filter((f) => campaignOf(f) === role).sort();
}

function formatDetails(snaps) {
  const parts = [];
  for (const key of detailSnapshotKeys) {
    const value = snaps[key];
    if (
      value === null ||
      value === undefined ||
      value === "" ||
      (Array.isArray(value) && value.length === 0)
    ) {
      continue;
    }
    const serialized =
      typeof value === "string" ? value : JSON.stringify(value);
    parts.push(`${key}=${serialized.slice(0, 180)}`);
  }
  return parts.join("; ");
}

/** Count each distinct item of a violation, with the first state showing it. */
function addItems(items, found, occurrence) {
  for (const item of found) {
    const existing = items.get(item);
    if (existing) {
      existing.count += 1;
    } else {
      items.set(item, { count: 1, ...occurrence });
    }
  }
}

function itemLines(items) {
  if (items.size < 2) {
    // a single item is already in the details of the violation
    return [];
  }
  const sorted = Array.from(items.entries()).sort(
    (a, b) => b[1].count - a[1].count,
  );
  const lines = [`  - Distinct items (${items.size}):`];
  for (const [item, info] of sorted.slice(0, MAX_LISTED_ITEMS)) {
    lines.push(
      `    - \`${item}\` (x${info.count}) - first in \`${info.file}\` state #${info.state}, ${info.url}`,
    );
  }
  if (sorted.length > MAX_LISTED_ITEMS) {
    lines.push(`    - ... and ${sorted.length - MAX_LISTED_ITEMS} more`);
  }
  return lines;
}

async function summarizeTraceFile(fileName, stats) {
  const child = spawn("docker", traceArgs(fileName), {
    stdio: ["ignore", "pipe", "pipe"],
    env: {
      ...process.env,
      BOMBADIL_WORKDIR: outDir,
      BOMBADIL_SPECS_DIR: __dirname,
    },
  });

  let stderr = "";
  child.stderr.on("data", (chunk) => {
    stderr += chunk.toString();
  });

  const rl = readline.createInterface({
    input: child.stdout,
    crlfDelay: Infinity,
  });

  for await (const line of rl) {
    const trimmed = line.trim();
    if (!trimmed) {
      continue;
    }
    let obj;
    try {
      obj = JSON.parse(trimmed);
    } catch {
      continue;
    }
    if (!obj.metadata) {
      continue;
    }

    stats.states += 1;
    const meta = obj.metadata;
    const url = meta.state?.url || "";
    if (url) {
      stats.urls.add(url);
    }

    const snaps = {};
    for (const s of meta.snapshots || []) {
      snaps[s.name] = s.value;
    }
    const status = String(snaps.responseStatus ?? "none");
    stats.statuses.set(status, (stats.statuses.get(status) || 0) + 1);

    const a11y = snaps.a11yStats;
    if (a11y && typeof a11y === "object" && url) {
      if ((a11y.unlabeledIconButtons || 0) > 0) {
        stats.unlabeledBtnUrls.add(url);
      }
      if ((a11y.missingAltImages || 0) > 0) {
        stats.missingAltUrls.add(url);
      }
      if ((a11y.emptyLinks || 0) > 0) {
        stats.emptyLinkUrls.add(url);
      }
      if ((a11y.invalidFieldsWithoutDescribedBy || 0) > 0) {
        stats.invalidNoDescUrls.add(url);
      }
      if ((a11y.missingMainHeading || 0) > 0) {
        stats.missingH1Urls.add(url);
      }
    }

    for (const v of meta.violations || []) {
      const name = typeof v === "object" && v !== null ? v.name || JSON.stringify(v) : String(v);
      let violation = stats.violations.get(name);
      if (!violation) {
        violation = {
          count: 0,
          items: new Map(),
          file: fileName,
          state: obj.index,
          status,
          url,
          details: formatDetails(snaps),
        };
        stats.violations.set(name, violation);
      }
      violation.count += 1;
      addItems(violation.items, violationItems(name, snaps), {
        file: fileName,
        state: obj.index,
        url,
      });
    }
  }

  const exitCode = await new Promise((resolve, reject) => {
    child.on("error", reject);
    child.on("close", resolve);
  });

  if (exitCode !== 0) {
    throw new Error(
      `Failed reading trace ${fileName} (exit ${exitCode}): ${stderr.trim()}`,
    );
  }
}

async function main() {
  const allFiles = fs
    .readdirSync(outDir)
    .filter((f) => f.endsWith(".bin"))
    .sort();
  const roles = detectRoles(allFiles);

  const lines = ["## Bombadil UI Fuzzing Summary", ""];

  if (roles.length === 0 || allFiles.length === 0) {
    lines.push("No trace files found in `" + outDir + "`.");
    const output = lines.join("\n") + "\n";
    process.stdout.write(output);
    if (process.env.GITHUB_STEP_SUMMARY) {
      fs.appendFileSync(process.env.GITHUB_STEP_SUMMARY, output);
    }
    return;
  }

  lines.push(
    "| Role | Runs | States | Distinct URLs | HTTP Statuses | Violations | A11y URLs (btn / alt / link / desc / h1) |",
  );
  lines.push("| :--- | ---: | ---: | ---: | :--- | :--- | :--- |");

  const violationDetails = [];
  const rolesWithoutState = [];

  for (const role of roles) {
    const files = filesForRole(allFiles, role);
    const stats = {
      runs: files.length,
      states: 0,
      urls: new Set(),
      statuses: new Map(),
      violations: new Map(),
      unlabeledBtnUrls: new Set(),
      missingAltUrls: new Set(),
      emptyLinkUrls: new Set(),
      invalidNoDescUrls: new Set(),
      missingH1Urls: new Set(),
    };

    for (const file of files) {
      await summarizeTraceFile(file, stats);
    }

    if (stats.states === 0) {
      rolesWithoutState.push(role);
    }

    const statusText =
      stats.statuses.size > 0
        ? Array.from(stats.statuses.entries())
            .sort((a, b) => a[0].localeCompare(b[0]))
            .map(([code, count]) => `${code}: ${count}`)
            .join(", ")
        : "none";

    const violationText =
      stats.violations.size > 0
        ? Array.from(stats.violations.entries())
            .map(([name, info]) => `\`${name}\` (x${info.count})`)
            .join(", ")
        : stats.states > 0
          ? "none"
          : "not tested";

    lines.push(
      `| \`${role}\` | ${stats.runs} | ${stats.states} | ${stats.urls.size} | ${statusText} | ${violationText} | ${stats.unlabeledBtnUrls.size} / ${stats.missingAltUrls.size} / ${stats.emptyLinkUrls.size} / ${stats.invalidNoDescUrls.size} / ${stats.missingH1Urls.size} |`,
    );

    for (const [name, info] of stats.violations.entries()) {
      violationDetails.push({ role, name, ...info });
    }
  }

  lines.push("");

  if (rolesWithoutState.length > 0) {
    lines.push(
      `**Incomplete:** no trace to read for ${rolesWithoutState.map((r) => `\`${r}\``).join(", ")}.`,
      "",
    );
  }

  if (violationDetails.length > 0) {
    lines.push("### Violations", "");
    for (const item of violationDetails) {
      lines.push(
        `- **\`${item.role}\` / \`${item.name}\`** (x${item.count}) - \`${item.file}\` state #${item.state}, HTTP ${item.status}`,
      );
      lines.push(`  - URL: ${item.url}`);
      if (item.details) {
        lines.push(`  - Details: ${item.details}`);
      }
      lines.push(...itemLines(item.items));
      lines.push(
        `  - Inspect: \`make test-bombadil-inspect TRACE=/work/${item.file}\``,
      );
    }
  } else {
    lines.push("No property violations detected in the traces above.");
  }

  const output = lines.join("\n") + "\n";
  process.stdout.write(output);
  if (process.env.GITHUB_STEP_SUMMARY) {
    fs.appendFileSync(process.env.GITHUB_STEP_SUMMARY, output);
  }
}

main().catch((err) => {
  console.error("[bombadil-summary] FAILED:", err.message);
  process.exit(1);
});
