// Run with node --test ci/model-library.test.js and PHP 8.3.
// Install the Drupal Composer dependencies first. The S3 test runs on loopback.
// An open TCP port alone cannot confirm a scanner has usable signatures.
const assert = require("node:assert/strict");
const { execFile } = require("node:child_process");
const { createServer: createHttpServer } = require("node:http");
const { createServer } = require("node:net");
const { join } = require("node:path");
const { test } = require("node:test");
const { promisify } = require("node:util");

const script = join(__dirname, "../services/drupal/scripts/ecs/check-model-library.php");
const php = (args, enabled = "0") => promisify(execFile)("php", args, {
  env: { PATH: process.env.PATH, WEBCMS_MODEL_LIBRARY: enabled },
  timeout: 10000,
});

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
  const check = () => php([
    "-r", `
      require $argv[1];
      require dirname($argv[1], 3) . '/vendor/autoload.php';
      $opts = [
        'region' => 'us-east-1',
        'version' => '2006-03-01',
        'endpoint' => $argv[2],
        'use_path_style_endpoint' => TRUE,
        'retries' => 0,
      ];
      $signed = new Aws\\S3\\S3Client($opts + ['credentials' => ['key' => 'fixture', 'secret' => 'fixture']]);
      $anonymous = new Aws\\S3\\S3Client($opts + ['credentials' => FALSE]);
      try {
        exit(model_storage_ready($signed, $anonymous, 'site-uploads') ? 0 : 1);
      }
      catch (Aws\\S3\\Exception\\S3Exception $e) {
        exit($e->getStatusCode() === 403 ? 1 : 2);
      }
    `, script, `http://127.0.0.1:${server.address().port}`,
  ]);
  await check();
  assert.equal(key, undefined);
  for (failure of ["write", "metadata", "read", "public", "missing", "corrupt", "cleanup"]) {
    await assert.rejects(check(), { code: 1 });
    assert.equal(key, undefined, failure);
  }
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
