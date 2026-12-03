"""Publish immutable candidate/release manifests; never build images or create git tags."""

import json
import os
import re
import subprocess
import sys
from pathlib import Path
from urllib.error import HTTPError
from urllib.request import HTTPRedirectHandler, Request, build_opener

TARGETS = ("drupal", "nginx", "drush")
VERSION = re.compile(r"v(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)")
SHA = re.compile(r"[0-9a-f]{40}")
DIGEST = re.compile(r"sha256:[0-9a-f]{64}")
REGISTRY = re.compile(
    r"(?P<account>[0-9]{12})\.dkr\.ecr\.(?P<region>[a-z0-9-]+)\.amazonaws\.com(?:\.cn)?"
)


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        # Never forward JOB-TOKEN to an object-storage or other redirected host.
        raise ValueError("Configure proxied package downloads; redirects are not permitted")


def required(name):
    value = os.environ.get(name, "")
    if not value:
        raise ValueError(f"{name} is required")
    return value


def command(*args):
    # Capture failures: do not dump tool output that might contain credentials.
    result = subprocess.run(args, capture_output=True, text=True, check=False, timeout=120)
    if result.returncode:
        raise RuntimeError(f"{args[0]} failed")
    return result.stdout.strip()


def validate(manifest):
    if manifest.get("schema_version") != 1 or not SHA.fullmatch(manifest.get("source_sha", "")):
        raise ValueError("Invalid manifest schema or source SHA")
    if manifest.get("source_project_id") != required("CI_PROJECT_ID"):
        raise ValueError("Candidate belongs to another project")
    if not re.fullmatch(r"[1-9][0-9]*", str(manifest.get("staging_pipeline_id", ""))):
        raise ValueError("Missing staging pipeline provenance")
    if set(manifest.get("images", {})) != set(TARGETS):
        raise ValueError("A release requires exactly drupal, nginx and drush")
    registry = required("WEBCMS_REPO_URL")
    for target in TARGETS:
        image = manifest["images"][target]
        expected = f"{registry}/webcms-preproduction-stage-{target}"
        if image.get("repository") != expected or not DIGEST.fullmatch(image.get("digest", "")):
            raise ValueError(f"Invalid candidate image: {target}")
    return manifest


def package_url(package, version):
    return (
        f'{required("CI_API_V4_URL")}/projects/{required("CI_PROJECT_ID")}'
        f"/packages/generic/{package}/{version}/manifest.json"
    )


def request(url, data=None):
    if not url.startswith("https://"):
        raise ValueError("Package registry must use HTTPS")
    req = Request(
        url, data=data, method="PUT" if data is not None else "GET",
        headers={"JOB-TOKEN": required("CI_JOB_TOKEN"), "Content-Type": "application/json"},
    )
    try:
        with build_opener(NoRedirect()).open(req, timeout=60) as response:
            return response.read()
    except HTTPError as error:
        if error.code == 404 and data is None:
            return None
        raise RuntimeError(f"Package registry request failed (HTTP {error.code})") from None


def store(package, version, manifest):
    """Idempotent retries only; package duplicate uploads must also be disabled in GitLab."""
    url = package_url(package, version)
    existing = request(url)
    if existing is not None:
        if json.loads(existing) != manifest:
            raise ValueError(f"{package}/{version} already maps to different artifacts")
        return
    request(url, json.dumps(manifest, sort_keys=True).encode())
    # Detect conflicting publication rather than approving a different bundle.
    if json.loads(request(url)) != manifest:
        raise ValueError("Published manifest verification failed")


def candidate():
    sha = required("CI_COMMIT_SHA")
    if not SHA.fullmatch(sha) or required("CI_COMMIT_BRANCH") != "staging":
        raise ValueError("Candidates must originate from a full staging commit SHA")
    registry = REGISTRY.fullmatch(required("WEBCMS_REPO_URL"))
    if not registry:
        raise ValueError("WEBCMS_REPO_URL must be a private ECR registry hostname")
    images = {}
    for target in TARGETS:
        # Kaniko's build artifact, NOT a newly resolved mutable tag, identifies what was built.
        digest = Path(f"image-digests/stage/{target}.digest").read_text().strip()
        if not DIGEST.fullmatch(digest):
            raise ValueError(f"Invalid build digest: {target}")
        repository = f"webcms-preproduction-stage-{target}"
        observed = json.loads(command(
            "aws", "ecr", "describe-images", "--repository-name", repository,
            "--registry-id", registry["account"], "--region", registry["region"],
            "--image-ids", f"imageTag=staging-{sha}", "--output", "json",
        ))["imageDetails"][0]["imageDigest"]
        if observed != digest:
            raise ValueError(f"Staging tag no longer matches build artifact: {target}")
        images[target] = {
            "repository": f'{required("WEBCMS_REPO_URL")}/{repository}', "digest": digest,
        }
    manifest = validate({
        "schema_version": 1,
        "source_project_id": required("CI_PROJECT_ID"),
        "source_sha": sha,
        "staging_pipeline_id": required("CI_PIPELINE_ID"),
        "images": images,
    })
    store("webcms-candidate", sha, manifest)
    Path("candidate-manifest.json").write_text(json.dumps(manifest, indent=2) + "\n")


def publish():
    version = required("CI_COMMIT_TAG")
    if not VERSION.fullmatch(version):
        raise ValueError("Only stable vMAJOR.MINOR.PATCH releases are supported")
    sha = required("CI_COMMIT_SHA")
    if not SHA.fullmatch(sha):
        raise ValueError("Invalid source SHA")
    # A GitHub tag must point at the exact approved staging commit, not a merge parent
    # guessed from a moving branch. The mirrored tag pipeline never rebuilds that commit.
    content = request(package_url("webcms-candidate", sha))
    if content is None:
        raise ValueError("No approved staging candidate exists for this exact commit")
    manifest = validate(json.loads(content))
    if manifest["source_sha"] != sha:
        raise ValueError("Candidate SHA does not match the release tag")
    manifest["version"] = version
    store("webcms-release", version, manifest)
    Path("release-manifest.json").write_text(json.dumps(manifest, indent=2) + "\n")


if __name__ == "__main__":
    try:
        if os.environ.get("CI_COMMIT_REF_PROTECTED") != "true":
            raise ValueError("Release publication requires a protected branch or tag")
        {"candidate": candidate, "publish": publish}[sys.argv[1]]()
    except Exception as error:
        # Intentionally omit response bodies and credential-bearing request headers.
        detail = str(error) if isinstance(error, (ValueError, RuntimeError)) else type(error).__name__
        print(f"Release failed: {detail}", file=sys.stderr)
        sys.exit(1)
