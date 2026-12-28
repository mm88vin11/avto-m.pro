#!/usr/bin/env python3
"""Offline CLI regression tests. All files use synthetic suppliers and synthetic identifiers."""
import json
import os
from pathlib import Path
import runpy
import subprocess
import sys
import tempfile
import unittest

TOOLS = Path(__file__).resolve().parent
CLI = TOOLS / 'check-supplier-sample.py'
DEMO = TOOLS / 'supplier-sample'
CANARY = 'NEVER_PRINT_235719'


def load_demo(path):
    return json.loads(path.read_text(encoding='utf-8'))


class SupplierSample(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory(prefix='avtom_sample_test_')
        self.addCleanup(temp.cleanup)
        self.root = Path(temp.name)
        self.map = load_demo(DEMO / 'mapping.json')
        self.data = load_demo(DEMO / 'response.json')
        self.rows = self.data['ответ']['предложения']
        self.row = self.rows[0]

    def cli(self, *args, code=0, extra=None, app=CLI):
        result = subprocess.run([sys.executable, str(app), '--json', *args],
                                cwd=self.root, env=dict(os.environ, **(extra or {})),
                                capture_output=True, text=True, timeout=20)
        self.assertNotIn(CANARY, result.stdout + result.stderr)
        self.assertEqual(result.stderr, '')
        self.assertEqual(result.returncode, code, result.stdout)
        out = json.loads(result.stdout)
        self.assertEqual(out['ok'], code == 0)
        return out

    def check(self, expected=None, source=None):
        for name, payload in [('map.json', self.map), ('answer.json', self.data if source is None else source)]:
            content = payload if isinstance(payload, bytes) else json.dumps(payload, ensure_ascii=False).encode()
            (self.root / name).write_bytes(content)
        out = self.cli('map.json', 'answer.json', code=1 if expected else 0)
        if expected:
            self.assertEqual(out['error'], expected)
        return out

    def test_demo_uses_actual_cost_median_and_margin(self):
        result = self.cli('--demo')
        self.assertEqual((result['cost'], result['quantity'], result['days'], result['attributes']), ('790.01', 7, 2, 2))
        self.assertEqual(result['simulation'], {
            'retail': '1185.02', 'eta_days': 3, 'median': '1250.00', 'expenses': '288.31',
            'profit': '106.70', 'margin_pct': 9, 'break_even': '1054.90', 'recommended': '1250.00',
            'target_met': False})
        self.map['simulation']['fees']['commission'] = 95
        self.check('simulation')

    def test_sku_brand_case_punctuation_and_warehouse(self):
        self.map['sku'] = ' 001-уп/А.2 '
        self.assertTrue(self.check()['available'])
        for key, value, reason in [('sku', '01-УП/А.2', 'sku'), ('sku', '001-УП/А2', 'sku'),
                                   ('sku', '001-УП/A.2', 'sku'), ('brand', 'Другой', 'brand'),
                                   ('warehouse', '7', 'warehouse')]:
            with self.subTest(value=value):
                old = self.map[key]
                self.map[key] = value
                self.check(reason)
                self.map[key] = old
        self.map['warehouse'] = '008'
        self.assertEqual(self.check()['quantity'], 3)
        self.map.pop('warehouse')
        self.map.pop('warehouse_column')
        self.assertIn('Несколько', self.check('response')['message'])

    def test_root_object_and_units(self):
        self.map.update(rows=[], cost_unit='rub', lead_unit='days')
        self.map.pop('simulation')
        self.row.update(цена='99,07', остаток=0, поставка=4)
        self.row['свойства']['length']['unit'] = 'см'
        self.row['свойства']['trade-okpd2'] = 'CANARY'
        for source in [self.row, [self.row]]:
            result = self.check(source=source)
            self.assertEqual((result['cost'], result['days'], result['attributes']), ('99.07', 4, 1))
            self.assertFalse(result['available'])
            self.assertNotIn('simulation', result)

    def test_fields_and_limits(self):
        for key, value in [('валюта', 'USD'), ('остаток', -1), ('остаток', True), ('поставка', 8761),
                           ('цена', '90,32'), ('цена', 0), ('цена', None), ('название', {})]:
            with self.subTest(key=key, value=value):
                old = self.row[key]
                self.row[key] = value
                self.check('response')
                self.row[key] = old
        self.map['rows'] = ['невозможный.путь']
        self.check('path')
        self.map['rows'] = []
        self.check('response', [{}] * 1001)
        self.check('response', [])
        self.map['fields']['qty'] = 'цена'
        self.check('mapping')

    def test_negative_examples(self):
        for name, reason in [('other-brand.json', 'brand'), ('error.json', 'supplier')]:
            result = self.cli(DEMO / 'mapping.json', DEMO / name, code=1)
            self.assertEqual(result['error'], reason)
        self.assertIn('частоту', result['message'])

    def test_failure_even_with_cached_offer(self):
        for response in [dict(self.data, error=CANARY), dict(self.data, status=403), dict(self.data, success=False),
                         dict(self.data, statusCode=401), dict(self.data, ok=0),
                         {'ответ': {'errors': [CANARY], 'предложения': self.rows}}]:
            self.check('supplier', response)

    def test_data_only_no_credentials_secrets_or_execution(self):
        marker = self.root / 'executed'
        self.row['описание'] = f'<?php file_put_contents("{marker}","{CANARY}"); ?>'
        self.row['название'] = CANARY
        self.assertTrue(self.check()['has_description'])
        self.assertFalse(marker.exists())
        self.check('input', {'Authorization': CANARY})
        self.map['url'] = 'https://example.invalid/' + CANARY
        self.check('input')
        self.map.pop('url')
        self.map['fields']['sku'] = 'sku()'
        self.check('mapping')

    def test_refuses_bad_json_unsafe_paths_and_large_input(self):
        for value in [b'{"x":1,"x":2}', b'{', b'[1e309]', b'["\xff"]', b'[]' + b' ' * 262143, b'true']:
            self.check('input', value)
        self.cli('map.json', 'app/config.php', code=1)
        self.cli('map.json', 'https://example.invalid/' + CANARY, code=1)
        if os.name == 'posix':
            (self.root / 'link.json').symlink_to(self.root / 'answer.json')
            self.assertEqual(self.cli('map.json', 'link.json', code=1)['error'], 'input')

    def test_private_copy_and_no_php_env_override(self):
        app = self.root / 'app'
        copy_code = runpy.run_path(str(CLI))['copy_code']
        copy_code(self.root)
        self.assertTrue((app / 'commerce/supplier_rest.php').exists())
        self.assertFalse((app / 'config.php').exists())
        self.assertFalse((app / 'lib/bootstrap.php').exists())
        self.assertFalse((app / 'data').exists())
        self.assertTrue(all(p.suffix == '.php' for p in app.rglob('*') if p.is_file()))
        (self.root / 'php.ini').write_text('auto_prepend_file = prepend.php\n')
        (self.root / 'prepend.php').write_text('<?php exit(2);')
        self.cli('--demo', extra={'PHPRC': str(self.root / 'php.ini'), 'PHP_INI_SCAN_DIR': str(self.root)})
        self.cli('--demo', code=2, extra={'PATH': str(self.root)})


if __name__ == '__main__':
    unittest.main(verbosity=2)
