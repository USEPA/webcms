"""Offline release contract tests: no GitLab, AWS or git mutation."""

import copy
import json
import os
import unittest
from unittest.mock import patch

import release


class ReleaseTests(unittest.TestCase):
    def setUp(self):
        self.env = patch.dict(os.environ, {
            "CI_PROJECT_ID": "42",
            "WEBCMS_REPO_URL": "111111111111.dkr.ecr.us-east-1.amazonaws.com",
            "CI_API_V4_URL": "https://gitlab.example/api/v4",
            "CI_COMMIT_SHA": "a" * 40,
            "CI_COMMIT_TAG": "v1.2.3",
        }, clear=True)
        self.env.start()
        self.addCleanup(self.env.stop)
        self.manifest = {
            "schema_version": 1, "source_project_id": "42",
            "source_sha": "a" * 40, "staging_pipeline_id": "123",
            "images": {
                target: {
                    "repository": f'{os.environ["WEBCMS_REPO_URL"]}/webcms-preproduction-stage-{target}',
                    "digest": "sha256:" + str(index) * 64,
                } for index, target in enumerate(release.TARGETS)
            },
        }

    def test_stable_version_contract(self):
        for version in ("v0.0.0", "v1.2.3", "v12.30.400"):
            self.assertIsNotNone(release.VERSION.fullmatch(version))
        for version in ("1.2.3", "v01.2.3", "v1.2.3-rc.1", "v1.2.3\n", "../v1.2.3"):
            self.assertIsNone(release.VERSION.fullmatch(version))

    def test_valid_candidate(self):
        self.assertEqual(release.validate(self.manifest), self.manifest)

    def test_missing_target(self):
        del self.manifest["images"]["drush"]
        with self.assertRaises(ValueError):
            release.validate(self.manifest)

    def test_untrusted_repository(self):
        self.manifest["images"]["nginx"]["repository"] = "other.example/nginx"
        with self.assertRaises(ValueError):
            release.validate(self.manifest)

    def test_bad_digest(self):
        self.manifest["images"]["drupal"]["digest"] = "latest"
        with self.assertRaises(ValueError):
            release.validate(self.manifest)

    def test_idempotent_publication(self):
        with patch.object(release, "request", return_value=json.dumps(self.manifest).encode()) as request:
            release.store("webcms-candidate", "a" * 40, self.manifest)
            self.assertEqual(request.call_count, 1)

    def test_conflicting_publication(self):
        changed = copy.deepcopy(self.manifest)
        changed["source_sha"] = "b" * 40
        with patch.object(release, "request", return_value=json.dumps(changed).encode()) as request:
            with self.assertRaises(ValueError):
                release.store("webcms-candidate", "a" * 40, self.manifest)
            self.assertEqual(request.call_count, 1)

    def test_tag_without_approved_candidate(self):
        with patch.object(release, "request", return_value=None):
            with self.assertRaises(ValueError):
                release.publish()

    def test_credentials_are_not_forwarded_on_redirect(self):
        with self.assertRaises(ValueError):
            release.NoRedirect().redirect_request(None, None, 302, "", {}, "https://other.example")

    def test_upload_uses_gitlab_put_method(self):
        import io
        with patch.dict(os.environ, {"CI_JOB_TOKEN": "test-token"}), \
                patch.object(release, "build_opener") as build:
            build.return_value.open.return_value.__enter__.return_value = io.BytesIO(b"ok")
            release.request("https://gitlab.example/package", b"{}")
            request = build.return_value.open.call_args.args[0]
            self.assertEqual(request.get_method(), "PUT")
            self.assertEqual(request.get_header("Job-token"), "test-token")

    def test_tag_must_match_candidate_exactly(self):
        self.manifest["source_sha"] = "b" * 40
        with patch.object(release, "request", return_value=json.dumps(self.manifest).encode()):
            with self.assertRaises(ValueError):
                release.publish()

    def test_publication_preserves_candidate_image_digests(self):
        with patch.object(release, "request", return_value=json.dumps(self.manifest).encode()), \
                patch.object(release, "store") as store, \
                patch.object(release.Path, "write_text"):
            release.publish()
            package, version, manifest = store.call_args.args
            self.assertEqual((package, version), ("webcms-release", "v1.2.3"))
            self.assertEqual(manifest["images"], self.manifest["images"])
            self.assertEqual(manifest["version"], "v1.2.3")

    def test_candidate_rejects_changed_source_tag(self):
        with patch.dict(os.environ, {
            "CI_COMMIT_BRANCH": "staging", "CI_PIPELINE_ID": "123",
        }), patch.object(release.Path, "read_text", return_value="sha256:" + "a" * 64), \
                patch.object(release, "command", return_value=json.dumps({
                    "imageDetails": [{"imageDigest": "sha256:" + "b" * 64}],
                })), patch.object(release, "store") as store:
            with self.assertRaises(ValueError):
                release.candidate()
            store.assert_not_called()

    def test_candidate_requires_pipeline_provenance(self):
        self.manifest["staging_pipeline_id"] = ""
        with self.assertRaises(ValueError):
            release.validate(self.manifest)


if __name__ == "__main__":
    unittest.main()
