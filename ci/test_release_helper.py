"""Exercise the real helper's detection function; never execute its push/deploy path."""

import os
from pathlib import Path
import shlex
import shutil
import subprocess
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[1]


class BuildDetectionTests(unittest.TestCase):
    def detection_result(self, filename):
        text = (ROOT / "scripts/push-dev.sh").read_text(encoding="utf-8")
        start = text.index("check_build_required() {")
        end = text.index("\n# Determine if build is needed", start)
        function = text[start:end]
        # This shell defines a Git function before loading ONLY the detection function.
        # It cannot reach the helper's real git push or pipeline trigger code.
        script = """
git() {
  case "$1" in
    rev-parse) return 0 ;;
    diff) printf '%s\\n' "$TEST_CHANGED_FILE" ;;
    *) return 99 ;;
  esac
}
""" + function + "\ncheck_build_required\n"
        with tempfile.TemporaryDirectory(prefix="release-helper-test-") as directory:
            path = Path(directory) / "detect.sh"
            path.write_text(script, encoding="utf-8", newline="\n")
            bash = shutil.which("bash") if os.name != "nt" else None
            if bash:
                command = [bash, str(path)]
            else:
                # Git for Windows supplies its own Bash to shell aliases, even when
                # bash.exe is not on the user's normal PATH. This -c is ephemeral.
                command = [
                    "git", "--no-pager", "-C", str(ROOT), "-c",
                    f"alias.release-helper-test=!bash {shlex.quote(path.as_posix())}",
                    "release-helper-test",
                ]
            environment = {**os.environ, "TEST_CHANGED_FILE": filename}
            result = subprocess.run(
                command, env=environment, capture_output=True, text=True,
                encoding="utf-8", errors="replace", timeout=20,
            )
            self.assertIn(result.returncode, (0, 1), result.stderr)
            return result.returncode

    def test_baked_in_files_require_a_build(self):
        for filename in (
            "services/drupal/web/modules/custom/example/example.module",
            "services/drupal/config/sync/example.yml",
            "services/drupal/drush/Commands/Example.php",
            "services/drupal/web/themes/example/templates/node.html.twig",
            ".gitlab/release.yml",
        ):
            with self.subTest(filename=filename):
                self.assertEqual(self.detection_result(filename), 0)

    def test_unrelated_documentation_can_reuse_existing_image(self):
        self.assertEqual(self.detection_result("README.md"), 1)


if __name__ == "__main__":
    unittest.main()
