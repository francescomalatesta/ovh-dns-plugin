#!/usr/bin/env python3
"""Work out and write releases from CHANGELOG.md (Keep a Changelog format).

  release.py plan  --changelog CHANGELOG.md --tags "<git tag -l output>" [--bump major|minor|patch]
  release.py apply --changelog CHANGELOG.md --version X.Y.Z --today YYYY-MM-DD [--manifest composer.json]

`plan` prints JSON: {"action": "none" | "release" | "publish-existing", "version", "bump", "reason", "notes"}.
  - publish-existing: the newest version section has no tag yet; publish it as it is.
  - release: the [Unreleased] section has entries; `apply` moves them into a new version section.
`apply` rewrites the changelog for a "release" plan and, with --manifest, the "version" of the plugin manifest.

Bump rules:
  Removed, or an entry starting with **BREAKING**  -> major (minor before 1.0.0)
  Added, Changed, Deprecated                       -> minor
  only Fixed and/or Security                       -> patch
"""

from __future__ import annotations

import argparse
import json
import re
import sys
from dataclasses import dataclass, field

SECTION = re.compile(r"^## \[(?P<name>[^\]]+)\](?:\s*-\s*(?P<date>\S+))?\s*$")
SUBSECTION = re.compile(r"^### (?P<name>.+?)\s*$")
VERSION = re.compile(r"^(\d+)\.(\d+)\.(\d+)$")
ENTRY = re.compile(r"^\s*[-*] \S")

MAJOR_SECTIONS = {"removed"}
MINOR_SECTIONS = {"added", "changed", "deprecated"}
PATCH_SECTIONS = {"fixed", "security"}


@dataclass
class Section:
    name: str
    heading: str
    body: list[str] = field(default_factory=list)

    @property
    def is_version(self) -> bool:
        return VERSION.match(self.name) is not None

    def entries(self) -> dict[str, list[str]]:
        """Entries by subsection name (lower case)."""
        result: dict[str, list[str]] = {}
        current = ""
        for line in self.body:
            match = SUBSECTION.match(line)
            if match:
                current = match.group("name").lower()
                continue
            if ENTRY.match(line):
                result.setdefault(current, []).append(line.strip())
        return result

    def notes(self) -> str:
        return "\n".join(self.body).strip() + "\n"


@dataclass
class Changelog:
    preamble: list[str]
    sections: list[Section]

    @classmethod
    def parse(cls, text: str) -> "Changelog":
        preamble: list[str] = []
        sections: list[Section] = []
        for line in text.splitlines():
            match = SECTION.match(line)
            if match:
                sections.append(Section(match.group("name").strip(), line))
            elif sections:
                sections[-1].body.append(line)
            else:
                preamble.append(line)
        return cls(preamble, sections)

    def render(self) -> str:
        lines = list(self.preamble)
        for section in self.sections:
            lines.append(section.heading)
            lines.extend(section.body)
        return "\n".join(lines).rstrip("\n") + "\n"

    def unreleased(self) -> Section | None:
        return next((s for s in self.sections if s.name.lower() == "unreleased"), None)

    def versions(self) -> list[Section]:
        return [s for s in self.sections if s.is_version]

    def latest_version(self) -> tuple[int, int, int]:
        parsed = [parse_version(s.name) for s in self.versions()]
        return max(parsed) if parsed else (0, 0, 0)


def parse_version(value: str) -> tuple[int, int, int]:
    match = VERSION.match(value)
    if not match:
        raise ValueError(f"not a version: {value}")
    return tuple(int(part) for part in match.groups())  # type: ignore[return-value]


def format_version(version: tuple[int, int, int]) -> str:
    return ".".join(str(part) for part in version)


def bump_for(entries: dict[str, list[str]]) -> tuple[str | None, str]:
    names = {name for name, items in entries.items() if items}
    breaking = any(re.sub(r"^[-*]\s+", "", item).startswith("**BREAKING**") for items in entries.values() for item in items)
    if not names:
        return None, "no unreleased entries"
    if breaking or names & MAJOR_SECTIONS:
        return "major", "breaking change" if breaking else "removed behaviour"
    if names & MINOR_SECTIONS:
        return "minor", "new or changed behaviour"
    if names <= PATCH_SECTIONS:
        return "patch", "fixes only"
    return "minor", "entries in " + ", ".join(sorted(names - PATCH_SECTIONS))


def next_version(current: tuple[int, int, int], bump: str) -> tuple[int, int, int]:
    major, minor, patch = current
    if bump == "major":
        # Before 1.0.0 a breaking change bumps the minor version (semver item 4).
        return (major, minor + 1, 0) if major == 0 else (major + 1, 0, 0)
    if bump == "minor":
        return (major, minor + 1, 0)
    if bump == "patch":
        return (major, minor, patch + 1)
    raise ValueError(f"unknown bump: {bump}")


def plan(text: str, tags: set[str], forced_bump: str | None = None) -> dict:
    changelog = Changelog.parse(text)

    versions = changelog.versions()
    if versions:
        newest = max(versions, key=lambda s: parse_version(s.name))
        if f"v{newest.name}" not in tags and newest.name not in tags:
            return {
                "action": "publish-existing",
                "version": newest.name,
                "bump": None,
                "reason": f"version {newest.name} is in the changelog but has no tag",
                "notes": newest.notes(),
            }

    unreleased = changelog.unreleased()
    entries = unreleased.entries() if unreleased else {}
    bump, reason = bump_for(entries)
    if bump is None:
        return {"action": "none", "version": None, "bump": None, "reason": reason, "notes": ""}

    if forced_bump:
        bump, reason = forced_bump, f"bump forced to {forced_bump}"

    version = format_version(next_version(changelog.latest_version(), bump))
    return {
        "action": "release",
        "version": version,
        "bump": bump,
        "reason": reason,
        "notes": unreleased.notes() if unreleased else "",
    }


def apply(text: str, version: str, today: str) -> str:
    parse_version(version)
    if not re.match(r"^\d{4}-\d{2}-\d{2}$", today):
        raise ValueError(f"not a date: {today}")

    changelog = Changelog.parse(text)
    if any(s.name == version for s in changelog.versions()):
        raise ValueError(f"version {version} is already in the changelog")

    unreleased = changelog.unreleased()
    if unreleased is None or not any(unreleased.entries().values()):
        raise ValueError("nothing to release under [Unreleased]")

    body = unreleased.body
    while body and not body[0].strip():
        body = body[1:]
    while body and not body[-1].strip():
        body = body[:-1]

    released = Section(version, f"## [{version}] - {today}", [""] + body + [""])
    unreleased.body = [""]
    index = changelog.sections.index(unreleased)
    changelog.sections.insert(index + 1, released)
    return changelog.render()


MANIFEST_VERSION = re.compile(r'^(\s*"version"\s*:\s*")([^"]*)(")', re.MULTILINE)


def manifest_version(text: str) -> str:
    match = MANIFEST_VERSION.search(text)
    if not match:
        raise ValueError('no "version" field in the manifest')
    return match.group(2)


def set_manifest_version(text: str, version: str) -> str:
    """Replace the manifest's top-level "version" value, keeping the rest of the file byte for byte."""
    parse_version(version)
    manifest_version(text)
    return MANIFEST_VERSION.sub(lambda m: m.group(1) + version + m.group(3), text, count=1)


def main(argv: list[str]) -> int:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    commands = parser.add_subparsers(dest="command", required=True)

    plan_parser = commands.add_parser("plan")
    plan_parser.add_argument("--changelog", default="CHANGELOG.md")
    plan_parser.add_argument("--tags", default="", help="existing tags, separated by whitespace")
    plan_parser.add_argument("--bump", choices=["major", "minor", "patch"], default=None)

    apply_parser = commands.add_parser("apply")
    apply_parser.add_argument("--changelog", default="CHANGELOG.md")
    apply_parser.add_argument("--version", required=True)
    apply_parser.add_argument("--today", required=True)
    apply_parser.add_argument("--manifest", default=None, help="composer.json whose version follows the release")

    args = parser.parse_args(argv)
    with open(args.changelog, encoding="utf-8") as handle:
        text = handle.read()

    if args.command == "plan":
        print(json.dumps(plan(text, set(args.tags.split()), args.bump), indent=2))
        return 0

    new_text = apply(text, args.version, args.today)
    new_manifest = None
    if args.manifest:
        with open(args.manifest, encoding="utf-8") as handle:
            new_manifest = set_manifest_version(handle.read(), args.version)

    with open(args.changelog, "w", encoding="utf-8") as handle:
        handle.write(new_text)
    if new_manifest is not None:
        with open(args.manifest, "w", encoding="utf-8") as handle:
            handle.write(new_manifest)
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
