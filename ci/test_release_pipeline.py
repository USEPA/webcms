"""CI contract regression tests; includes/templates still require server-side GitLab lint."""

from pathlib import Path
import unittest

import yaml

ROOT = Path(__file__).resolve().parents[1]
PIPELINE = yaml.safe_load((ROOT / ".gitlab-ci.yml").read_text(encoding="utf-8"))
RELEASE = yaml.safe_load((ROOT / ".gitlab/release.yml").read_text(encoding="utf-8"))


class ReleasePipelineTests(unittest.TestCase):
    def test_tag_pipelines_do_not_build_or_scan_nonexistent_version_images(self):
        for name in ("build:drupal:stage", "Prisma:Drupal", "Prisma:Nginx", "Prisma:Drush"):
            for rule in PIPELINE[name]["rules"]:
                self.assertNotIn("CI_COMMIT_TAG", rule.get("if", ""), name)

    def test_candidate_waits_for_scanners_and_both_languages(self):
        needs = {item["job"] for item in RELEASE["release:candidate"]["needs"]}
        self.assertTrue({
            "semgrep-sast", "gemnasium-dependency_scanning",
            "Prisma:Drupal", "Prisma:Nginx", "Prisma:Drush",
            "deploy:stage:apply-en", "deploy:stage:apply-es",
            "update:stage:en", "update:stage:es",
        }.issubset(needs))

    def test_release_mode_requires_successful_scans_applies_and_updates(self):
        for name in (
            "semgrep-sast", "gemnasium-dependency_scanning",
            "Prisma:Drupal", "Prisma:Nginx", "Prisma:Drush",
            "deploy:stage:apply-en", "deploy:stage:apply-es",
            "update:stage:en", "update:stage:es",
        ):
            rule = PIPELINE[name]["rules"][0]
            self.assertIn('RELEASES_ENABLED == "true"', rule["if"], name)
            self.assertIs(rule["allow_failure"], False, name)
        for language in ("en", "es"):
            needs = PIPELINE[f"update:stage:{language}"]["needs"]
            self.assertIn(f"deploy:stage:apply-{language}", [item["job"] for item in needs])

    def test_kaniko_digests_are_recorded_only_on_staging_builds(self):
        self.assertIn("--digest-file=", " ".join(PIPELINE["build:drupal:stage"]["script"]))
        self.assertNotIn("--digest-file=", " ".join(PIPELINE["build:drupal:dev"]["script"]))

    def test_dev_helper_does_not_skip_baked_in_application_changes(self):
        helper = (ROOT / "scripts/push-dev.sh").read_text(encoding="utf-8")
        self.assertIn('"^services/drupal/"', helper)
        self.assertIn('bash "$SCRIPT_DIR/trigger-pipeline.sh"', helper)


if __name__ == "__main__":
    unittest.main()
