// Run with node --test ci/model-library.test.js and PHP 8.3.
// An ordinary container directory can accept writes but loses them on restart.
// An open TCP port alone cannot confirm a scanner has usable signatures.
const assert = require("node:assert/strict");
const { execFile } = require("node:child_process");
const { mkdtempSync, readdirSync, realpathSync, rmSync } = require("node:fs");
const { createServer } = require("node:net");
const { tmpdir } = require("node:os");
const { join } = require("node:path");
const { test } = require("node:test");
const { promisify } = require("node:util");

const script = join(__dirname, "../services/drupal/scripts/ecs/check-model-library.php");
const php = (args, enabled = "0") => promisify(execFile)("php", args, {
  env: { PATH: process.env.PATH, WEBCMS_MODEL_LIBRARY: enabled },
  timeout: 10000,
});

test("sites without a library need no scanner or mount", async () => {
  await php([script]);
  await assert.rejects(php([script], "1"), { code: 1, stderr: /storage/ });
});

test("only the configured writable NFS mount accepts a probe", async (t) => {
  const path = mkdtempSync(join(tmpdir(), "models-"));
  t.after(() => rmSync(path, { recursive: true }));
  const probe = async (mount, type, mode) => {
    const result = await php([
      "-r", "require $argv[1]; exit(model_storage_ready(realpath($argv[2]), $argv[3]) ? 0 : 1);",
      script, path, `local ${mount} ${type} ${mode},sync 0 0`,
    ]);
    assert.equal(result.stderr, "");
  };
  const real = realpathSync(path);
  await assert.rejects(probe(real, "overlay", "rw"), { code: 1 });
  await assert.rejects(probe(real + "-old", "nfs4", "rw"), { code: 1 });
  await assert.rejects(probe(real, "nfs4", "ro"), { code: 1 });
  await probe(real, "nfs4", "rw");
  assert.deepEqual(readdirSync(path), []);
});

test("reject a scanner outside the private network", async () => {
  await php([
    "-r", "require $argv[1]; exit(model_scanner_private(['10.0.0.4', '172.31.2.3', '192.168.0.2']) ? 0 : 1);",
    script,
  ]);
  for (const address of ["169.254.169.254", "172.32.0.9", "127.0.0.1", "8.8.8.8"]) {
    await assert.rejects(php([
      "-r", "require $argv[1]; exit(model_scanner_private(['10.0.0.4', $argv[2]]) ? 0 : 1);",
      script, address,
    ]), { code: 1 });
  }
});

test("check the scanner over loopback without sending model data", async (t) => {
  let response;
  const server = createServer((client) => {
    client.once("data", (request) => {
      assert.equal(request.toString(), "nVERSION\n");
      client.end(response + "\n");
    });
  });
  await new Promise((resolve) => server.listen(0, "127.0.0.1", resolve));
  const { port } = server.address();
  t.after(() => {
    if (server.listening) server.close();
  });
  const check = async (reply) => {
    response = reply;
    await php([
      "-r", "require $argv[1]; exit(model_scanner_responds('127.0.0.1', (int) $argv[2]) ? 0 : 1);",
      script, String(port),
    ]);
  };
  await assert.rejects(check("PONG"), { code: 1 });
  await assert.rejects(check("ClamAV 1.4/1/abc\0def"), { code: 1 });
  await assert.rejects(check("ClamAV 1.4/1/Mon Feb 30 00:00:00 2026"), { code: 1 });
  const stamp = (hours) => {
    const date = new Date(Date.now() + hours * 3600000).toUTCString().split(" ");
    return `ClamAV 1.4/1/${date[0].slice(0, 3)} ${date[2]} ${date[1]} ${date[4]} ${date[3]}`;
  };
  await assert.rejects(check(stamp(-49)), { code: 1 });
  await assert.rejects(check(stamp(1)), { code: 1 });
  await check(stamp(-1));
  await check(stamp(-1).replace(/ 0(\d) /, "  $1 "));
  await new Promise((resolve) => server.close(resolve));
  await assert.rejects(check(stamp(-1)), { code: 1 });
});
