#!/usr/bin/env python3
"""End-to-end CLI tests. Only the synthetic example is used."""
import copy
import json
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile
import unittest

TOOLS = Path(__file__).resolve().parent
SCRIPT = TOOLS / "check-first-margin.py"
SAMPLE = TOOLS / "first-margin.json"
EXAMPLE = json.loads(SAMPLE.read_text("utf-8"))


class FirstMargin(unittest.TestCase):
    def invoke(self, value, status=0, *, executable=SCRIPT, env=None):
        source = value if isinstance(value, str) else json.dumps(value)
        command = [sys.executable, str(executable), "-", "--json"]
        run = subprocess.run(command, input=source, text=True, capture_output=True,
                             encoding="utf-8", env=env, timeout=20)
        self.assertEqual(run.returncode, status, run.stdout + run.stderr)
        self.assertEqual(run.stderr, "")
        return json.loads(run.stdout)

    def test_plan_report_and_components(self):
        result = self.invoke(EXAMPLE)
        self.assertEqual(result["money_unit"], "kopeck")
        self.assertEqual(result["components"]["B"], {"plan": 48000, "actual": 49600, "units": 2})
        self.assertEqual(result["plan"]["purchase"], 114000)
        self.assertEqual(result["actual"]["purchase"], 116600)
        self.assertEqual(result["actual"]["other"], 4800)
        self.assertEqual(result["plan"]["profit"], 58750)
        self.assertEqual(result["at_sale_price"]["profit"], 43650)
        self.assertEqual(result["actual"]["profit"], 36150)
        self.assertEqual(result["actual"]["margin_pct"], "15.72")
        self.assertEqual(result["actual"]["target_profit"], 46000)
        self.assertEqual(result["actual"]["gap"], -9850)
        self.assertFalse(result["target_met"])
        self.assertEqual(result["effects"], {"price": -15100, "purchase": -2600, "commission": -2300,
                         "shipping": -1800, "acquiring": 0, "tax": 0, "ads": 0, "other": -800})
        self.assertEqual(sum(result["effects"].values()), result["profit_delta"])
        self.assertEqual((result["minimum"], result["median"], result["recommended"]), (234235, 239500, 239500))

    def test_unbalanced_statement_never_shows_profit(self):
        for delta in (-1, 1):
            sample = copy.deepcopy(EXAMPLE)
            sample["report"]["payout"] = "1708.49" if delta < 0 else "1708.51"
            out = self.invoke(sample, 3)
            self.assertEqual(out["difference"], delta)
            self.assertEqual(out["calculated"], 170850)
            self.assertNotIn("actual", out)
            self.assertNotIn("target_met", out)

    def test_kopecks_tax_and_target(self):
        sample = copy.deepcopy(EXAMPLE)
        sample["components"] = [{"ref": "B1", "units": 2, "plan_unit": 150, "actual_unit": "150,00"}]
        sample["plan"].update(price="500.01", target_pct=30, commission_pct=0, acquiring_pct=0,
                              ads_pct=0, packing=0, other=0, shipping=20)
        sample["report"].update(revenue="500,01", commission=0, shipping=20, acquiring=0,
                                ads=0, other=0, payout="480,01")
        sample["seller"].update(tax=30.01, packing=0, other=0)
        sample["prices"] = {}
        out = self.invoke(sample)
        self.assertEqual(out["plan"]["tax"], 3001)
        self.assertEqual(out["actual"]["profit"], 15000)
        self.assertEqual(out["actual"]["margin_pct"], "30.00")
        self.assertFalse(out["target_met"], "rounded margin hides a one-kopeck miss")
        self.assertEqual(out["actual"]["gap"], -1)
        self.assertEqual(out["profit_delta"], 0)
        self.assertIsNone(out["median"])
        self.assertEqual(out["recommended"], out["minimum"])
        sample["seller"]["tax"] = 30
        out = self.invoke(sample)
        self.assertTrue(out["target_met"])
        self.assertEqual(out["actual"]["gap"], 0)
        self.assertEqual(out["effects"]["tax"], 1)

    def test_median_and_loss(self):
        sample = copy.deepcopy(EXAMPLE)
        sample["prices"] = {"wb": "2500", "ozon": "2500.01"}
        sample["components"][0]["actual_unit"] = 4000
        for market in ("ozon", "ym", "wb", "avito"):
            sample["market"] = market
            result = self.invoke(sample)
            self.assertEqual(result["median"], 250001)
            self.assertEqual(result["actual"]["profit"], -308850)
            self.assertFalse(result["target_met"])
            self.assertEqual(result["actual"]["profit"] - result["plan"]["profit"], result["profit_delta"])

    def test_refuse_invalid_or_unidentified_input(self):
        mutations = [
            ("report", "ads", None), ("report", "revenue", 0), ("report", "acquiring", -1),
            ("report", "other", "0.001"), ("seller", "tax", True), ("plan", "commission_pct", "1e2"),
            ("plan", "target_pct", 90), ("plan", "shipping", 10000001),
            ("prices", "wb", 0), ("prices", "other", 800), ("report", "unrecognized", "sensitive-value"),
        ]
        for group, key, value in mutations:
            with self.subTest(group=group, key=key, value=value):
                obj = copy.deepcopy(EXAMPLE)
                if value is None:
                    del obj[group][key]
                else:
                    obj[group][key] = value
                out = self.invoke(obj, 2)
                self.assertIn("error", out)
                self.assertNotIn("sensitive-value", str(out))
        for patch in ({"currency": "USD"}, {"market": "other"}, {"components": []},
                      {"components": EXAMPLE["components"] * 2}, {"extra": "secret"}):
            out = self.invoke({**EXAMPLE, **patch}, 2)
            self.assertNotIn("secret", str(out))
        for key, value in (("units", 0), ("units", 1.2), ("ref", "name@example.org"), ("plan_unit", "0")):
            obj = copy.deepcopy(EXAMPLE)
            obj["components"][0][key] = value
            self.invoke(obj, 2)
        for raw in ("{}", "{bad}", '{"x":0,"x":1}', " " * 65537, "[]" * 300):
            self.invoke(raw, 2)

    def test_local_only(self):
        # Build a release-shaped copy with no web bootstrap, server database or credentials.
        with tempfile.TemporaryDirectory() as tmp:
            project = Path(tmp)
            local = project / "tools" / SCRIPT.name
            local.parent.mkdir()
            shutil.copy2(SCRIPT, local)
            app = project / "site" / "app"
            for folder in ("lib", "commerce"):
                src = TOOLS.parent / "site" / "app" / folder
                dest = app / folder
                dest.mkdir(parents=True)
                for file in src.glob("*"):
                    if (file.suffix in (".sql", ".php") and not file.is_symlink() and file.is_file()
                            and file.name not in {"bootstrap.php", "private.php", "config.php", "db.php"}):
                        shutil.copy2(file, dest / file.name)
            (app / "config.php").write_text("<?php exit(93);", encoding="utf-8")
            before = set(project.rglob("*"))
            result = self.invoke(EXAMPLE, executable=local)
            self.assertEqual(result["actual"]["profit"], 36150)
            self.assertEqual(set(project.rglob("*")), before)
            missing = self.invoke(EXAMPLE, 1, executable=local, env={**os.environ, "PATH": tmp})
            self.assertIn("PHP", missing["error"])

    def test_human_readable_file(self):
        proc = subprocess.run([sys.executable, str(SCRIPT), str(SAMPLE)], capture_output=True,
                              cwd=TOOLS.parent, text=True, encoding="utf-8", timeout=20)
        self.assertEqual(proc.returncode, 0, proc.stderr)
        for needle in ("361,50", "15,72%", "98,50", "−226,00", "Упаковка"):
            self.assertIn(needle, proc.stdout)


if __name__ == "__main__":
    unittest.main(verbosity=2)
