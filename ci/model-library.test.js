// Run with node --test ci/model-library.test.js and PHP 8.3.
// Install the Drupal Composer dependencies first. The S3 test runs on loopback.
// An open TCP port alone cannot confirm a scanner has usable signatures.
const assert = require("node:assert/strict");
const { createHash } = require("node:crypto");
const { execFile } = require("node:child_process");
const { createServer: createHttpServer } = require("node:http");
const { createServer } = require("node:net");
const { join } = require("node:path");
const { test } = require("node:test");
const { promisify } = require("node:util");

const script = join(__dirname, "../services/drupal/scripts/ecs/check-model-library.php");
const php = (args, enabled = "0", extra = {}) => promisify(execFile)("php", args, {
  env: { PATH: process.env.PATH, WEBCMS_MODEL_LIBRARY: enabled, ...extra },
  timeout: 10000,
});

function reviewFixture() {
  const now = Math.floor(Date.now() / 1000);
  const review = {
    sha256: createHash("sha256").update("test archive").digest("hex"),
    scanned_at: now - 60, expires_at: now + 3600, verdict: "clean",
    reviewer: "Review desk", evidence: "Test result",
  };
  const valid = JSON.stringify([review]);
  return { valid, review, now };
}

test("sites without a library need no scanner or storage probe", async () => {
  await php([script]);
  await assert.rejects(php([script], "1"), { code: 1, stderr: /storage/ });
});

test("only accept private, readable objects and clean up after any read failure", async (t) => {
  let failure;
  let key;
  let object;
  const server = createHttpServer(async (req, res) => {
    assert.match(req.url, /^\/site-uploads\/models-3d-scenes\/[0-9a-f]{48}\.zip(?:\?|$)/);
    const path = req.url.split("?")[0];
    if (req.method === "HEAD" && !req.headers.authorization) {
      assert.equal(req.headers.authorization, undefined);
      assert.equal(path, key);
      res.writeHead(failure === "public" ? 200 : failure === "missing" ? 404 : 403);
    } else {
      assert.match(req.headers.authorization, /^AWS4-HMAC-SHA256 /);
      if (req.method === "PUT") {
        assert.equal(req.headers["if-none-match"], "*");
        assert.equal(req.headers["x-amz-acl"], undefined);
        assert.ok(req.headers["x-amz-checksum-sha256"]);
        assert.equal(key, undefined);
        if (failure === "write") {
          res.writeHead(403);
        } else {
          key = path;
          const chunks = [];
          for await (const chunk of req) chunks.push(chunk);
          object = Buffer.concat(chunks);
          assert.ok(object.length > 0);
        }
      } else {
        assert.equal(path, key);
        if (req.method === "HEAD") {
          res.writeHead(failure === "metadata" ? 403 : 200, {
            "Content-Length": object.length, ETag: '"fixture"',
          });
        } else if (req.method === "GET") {
          assert.equal(req.headers["if-match"], '"fixture"');
          assert.equal(req.headers.range, `bytes=0-${object.length - 1}`);
          if (failure === "read") res.writeHead(403);
          else res.write(failure === "corrupt" ? "wrong bytes" : object);
        } else {
          assert.equal(req.method, "DELETE");
          res.writeHead(failure === "cleanup" ? 403 : 204);
          key = undefined;
        }
      }
    }
    res.end();
  });
  await new Promise((resolve) => server.listen(0, "127.0.0.1", resolve));
  t.after(() => server.close());
  const bucket = {
    AWS_ACCESS_KEY_ID: "fixture",
    AWS_SECRET_ACCESS_KEY: "fixture",
    AWS_ENDPOINT_URL_S3: `http://127.0.0.1:${server.address().port}`,
    AWS_EC2_METADATA_DISABLED: "true",
    WEBCMS_S3_BUCKET: "site-uploads",
    WEBCMS_S3_REGION: "us-east-1",
  };
  const check = () => php([script], "1", {
    ...bucket, WEBCMS_MODEL_APPROVALS: reviewFixture().valid,
  });
  // Approved imports need the same private bucket, with no scanner daemon.
  await check();
  assert.equal(key, undefined);
  await assert.rejects(php([script], "1", bucket), { code: 1, stderr: /scanner/ });
  for (failure of ["write", "metadata", "read", "public", "missing", "corrupt", "cleanup"]) {
    await assert.rejects(check(), { code: 1, stderr: /storage/ });
    assert.equal(key, undefined, failure);
  }
});

test("approved mode only accepts complete, current and independent reviews", async () => {
  const { valid, review, now } = reviewFixture();
  const probe = async (raw, extra = {}) => php([script], "1", {
    WEBCMS_MODEL_APPROVALS: raw, ...extra,
  });
  // A current review advances to the required S3 check even without a scanner.
  await assert.rejects(probe(valid), { code: 1, stderr: /storage/ });
  for (const raw of [
    "", "[", "null", "[]", JSON.stringify({ 0: review }), JSON.stringify([review, review]),
    JSON.stringify([{ ...review, expires_at: now - 1 }]),
    JSON.stringify([{ ...review, scanned_at: now + 60 }]),
    JSON.stringify([{ ...review, verdict: "unknown" }]),
    JSON.stringify([{ ...review, unexpected: true }]),
    JSON.stringify([{ ...review, expires_at: now + 90 * 86400 }]),
    JSON.stringify(Array.from({ length: 17 }, (_, i) => ({
      ...review, sha256: createHash("sha256").update(String(i)).digest("hex"),
    }))),
    JSON.stringify([{ ...review, reviewer: "" }]),
    JSON.stringify([{ ...review, evidence: " " }]),
  ]) {
    await assert.rejects(probe(raw), { code: 1, stderr: /approval/ });
  }
  const scanner = { WEBCMS_MODEL_CLAMAV_HOST: "scanner.test", WEBCMS_MODEL_CLAMAV_PORT: "3310" };
  await assert.rejects(probe(valid, scanner), { code: 1, stderr: /approval/ });

  // Load the actual deployment overrides with synthetic database credentials.
  const settings = async (extra) => {
    const result = await php(["-r", `
      $app_root = '/nonexistent';
      $site_path = 'sites/default';
      require $argv[1];
      echo json_encode([$settings['upload_guard'], $config['clamav.settings']]);
    `, join(__dirname, "../services/drupal/web/sites/default/settings.php")], "1", {
      WEBCMS_DB_CREDS: '{"username":"","password":""}',
      WEBCMS_DB_CREDS_D7: '{"username":"","password":""}',
      ...extra,
    });
    return JSON.parse(result.stdout);
  };
  for (const [env, expected] of [
    [{ WEBCMS_MODEL_APPROVALS: valid }, [review]],
    [{ WEBCMS_MODEL_APPROVALS: "" }, []],
    [{ WEBCMS_MODEL_APPROVALS: valid, ...scanner }, []],
  ]) {
    const [guard, clamav] = await settings(env);
    assert.deepEqual(guard, {
      scan_scope: "integrations",
      package_policies: { models_3d_scene: { mode: "approved", approvals: expected } },
    });
    assert.equal(clamav.enabled, false);
  }
  const [guard, clamav] = await settings(scanner);
  assert.deepEqual(guard, { scan_scope: "integrations" });
  assert.deepEqual(clamav.mode_daemon_tcpip, { hostname: "scanner.test", port: 3310 });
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
