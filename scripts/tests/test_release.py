import os
import sys
import unittest

sys.path.insert(0, os.path.join(os.path.dirname(__file__), ".."))

import release  # noqa: E402

HEADER = """# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

"""


def changelog(unreleased: str, released: str = "## [0.1.0] - 2026-12-01\n\n### Added\n\n- First version\n") -> str:
    return HEADER + "## [Unreleased]\n" + unreleased + "\n" + released


TAGGED = {"v0.1.0"}


class BumpTest(unittest.TestCase):
    def assertRelease(self, unreleased: str, version: str, current: str = "0.1.0", tags=None):
        released = f"## [{current}] - 2026-12-01\n\n### Added\n\n- First version\n"
        result = release.plan(changelog(unreleased, released), tags or {f"v{current}"})
        self.assertEqual(result["action"], "release", result)
        self.assertEqual(result["version"], version)
        return result

    def test_added_is_minor(self):
        self.assertRelease("\n### Added\n\n- Private networks\n", "0.2.0")
        self.assertRelease("\n### Added\n\n- Private networks\n", "1.3.0", current="1.2.4")

    def test_changed_and_deprecated_are_minor(self):
        self.assertRelease("\n### Changed\n\n- Longer timeout\n", "1.3.0", current="1.2.4")
        self.assertRelease("\n### Deprecated\n\n- Old field\n", "1.3.0", current="1.2.4")

    def test_fixes_only_are_patch(self):
        self.assertRelease("\n### Fixed\n\n- Image matching\n", "0.1.1")
        self.assertRelease("\n### Fixed\n\n- A\n\n### Security\n\n- B\n", "1.2.5", current="1.2.4")

    def test_fix_with_addition_is_minor(self):
        self.assertRelease("\n### Added\n\n- A\n\n### Fixed\n\n- B\n", "1.3.0", current="1.2.4")

    def test_removed_is_major_from_one_and_minor_before(self):
        self.assertRelease("\n### Removed\n\n- Old field\n", "2.0.0", current="1.2.4")
        self.assertRelease("\n### Removed\n\n- Old field\n", "0.2.0")

    def test_breaking_entry_is_major(self):
        result = self.assertRelease("\n### Changed\n\n- **BREAKING** credentials renamed\n", "2.0.0", current="1.2.4")
        self.assertEqual(result["bump"], "major")
        self.assertRelease("\n### Fixed\n\n- **BREAKING** stricter validation\n", "0.2.0")

    def test_forced_bump(self):
        result = release.plan(changelog("\n### Fixed\n\n- A\n"), TAGGED, forced_bump="major")
        self.assertEqual(result["version"], "0.2.0")
        result = release.plan(changelog("\n### Fixed\n\n- A\n", "## [1.0.0] - 2026-12-01\n\n- x\n"), {"v1.0.0"}, forced_bump="major")
        self.assertEqual(result["version"], "2.0.0")


class NothingToReleaseTest(unittest.TestCase):
    def test_empty_unreleased(self):
        self.assertEqual(release.plan(changelog("\n"), TAGGED)["action"], "none")

    def test_headings_without_entries(self):
        self.assertEqual(release.plan(changelog("\n### Added\n\n### Fixed\n\n"), TAGGED)["action"], "none")

    def test_forced_bump_without_entries(self):
        self.assertEqual(release.plan(changelog("\n"), TAGGED, forced_bump="minor")["action"], "none")


class PublishExistingTest(unittest.TestCase):
    def test_untagged_newest_version_is_published_as_it_is(self):
        result = release.plan(changelog("\n"), set())
        self.assertEqual(result["action"], "publish-existing")
        self.assertEqual(result["version"], "0.1.0")
        self.assertEqual(result["notes"], "### Added\n\n- First version\n")

    def test_untagged_version_goes_before_unreleased_entries(self):
        result = release.plan(changelog("\n### Fixed\n\n- A\n"), set())
        self.assertEqual(result["action"], "publish-existing")

    def test_tag_without_v_prefix_counts(self):
        self.assertEqual(release.plan(changelog("\n"), {"0.1.0"})["action"], "none")

    def test_first_release_starts_from_zero(self):
        result = release.plan(HEADER + "## [Unreleased]\n\n### Added\n\n- OVH DNS provider\n", set())
        self.assertEqual((result["action"], result["version"]), ("release", "0.1.0"))


ROOT = os.path.join(os.path.dirname(__file__), "..", "..")


def read(name: str) -> str:
    with open(os.path.join(ROOT, name), encoding="utf-8") as handle:
        return handle.read()


class RepositoryTest(unittest.TestCase):
    """Checks on the real files; CI runs them on every commit, release commits included."""

    def test_the_real_changelog_is_understood(self):
        text = read("CHANGELOG.md")
        changelog = release.Changelog.parse(text)
        versions = [section.name for section in changelog.versions()]
        self.assertIsNotNone(changelog.unreleased())
        self.assertEqual(versions, sorted(versions, key=release.parse_version, reverse=True))

        untagged = release.plan(text, set())
        if versions:
            self.assertEqual((untagged["action"], untagged["version"]), ("publish-existing", versions[0]))
        else:
            self.assertIn(untagged["action"], {"none", "release"})

        tagged = release.plan(text, {f"v{version}" for version in versions})
        self.assertIn(tagged["action"], {"none", "release"})

    def test_the_manifest_version_follows_the_changelog(self):
        versions = [section.name for section in release.Changelog.parse(read("CHANGELOG.md")).versions()]
        expected = versions[0] if versions else "0.0.0"
        self.assertEqual(release.manifest_version(read("composer.json")), expected)


class ManifestTest(unittest.TestCase):
    MANIFEST = '{\n    "name": "a/b",\n    "version": "0.1.0",\n    "extra": {\n        "vito": {\n            "min_vito_version": "4.3.0"\n        }\n    }\n}\n'

    def test_only_the_version_changes(self):
        result = release.set_manifest_version(self.MANIFEST, "0.2.0")
        self.assertEqual(result, self.MANIFEST.replace('"version": "0.1.0"', '"version": "0.2.0"'))
        self.assertIn('"min_vito_version": "4.3.0"', result)

    def test_refuses_bad_input(self):
        with self.assertRaises(ValueError):
            release.set_manifest_version(self.MANIFEST, "v0.2.0")
        with self.assertRaises(ValueError):
            release.set_manifest_version('{"name": "a/b"}', "0.2.0")


class ApplyTest(unittest.TestCase):
    def test_entries_move_to_a_dated_version_section(self):
        text = changelog("\n### Fixed\n\n- Image matching\n")
        result = release.apply(text, "0.1.1", "2026-12-24")
        self.assertEqual(
            result,
            HEADER
            + "## [Unreleased]\n\n"
            + "## [0.1.1] - 2026-12-24\n\n### Fixed\n\n- Image matching\n\n"
            + "## [0.1.0] - 2026-12-01\n\n### Added\n\n- First version\n",
        )
        after = release.plan(result, {"v0.1.0", "v0.1.1"})
        self.assertEqual(after["action"], "none")

    def test_apply_refuses_an_existing_version(self):
        with self.assertRaises(ValueError):
            release.apply(changelog("\n### Fixed\n\n- A\n"), "0.1.0", "2026-12-24")

    def test_apply_refuses_an_empty_unreleased(self):
        with self.assertRaises(ValueError):
            release.apply(changelog("\n### Added\n\n"), "0.2.0", "2026-12-24")

    def test_apply_refuses_bad_input(self):
        with self.assertRaises(ValueError):
            release.apply(changelog("\n### Fixed\n\n- A\n"), "v0.1.1", "2026-12-24")
        with self.assertRaises(ValueError):
            release.apply(changelog("\n### Fixed\n\n- A\n"), "0.1.1", "24/12/2026")


if __name__ == "__main__":
    unittest.main()
