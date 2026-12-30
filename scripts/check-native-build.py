#!/usr/bin/env python3
"""Check native UI reproducibility without downloading or changing app files."""
import hashlib
import json
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile

ROOT = Path(__file__).resolve().parents[1]

def main():
    admin = ROOT / 'public/assets/admin'
    record = json.loads((admin / 'native-build.json').read_text())
    with tempfile.TemporaryDirectory(prefix='xboard-native-build-') as temp:
        temp = Path(temp)
        original = temp / 'original'
        original.mkdir()
        shutil.copytree(admin / 'assets', original / 'assets')
        shutil.copytree(admin / 'locales', original / 'locales')
        manifest = json.loads((admin / 'manifest.json').read_text())
        manifest['index.html']['file'] = record['upstream_entry']
        (original / 'manifest.json').write_text(json.dumps(manifest))
        subprocess.run([sys.executable, str(ROOT / 'scripts/build-admin-native.py'), '--source', str(original),
                        '--output', str(temp / 'output'), '--user-source', str(ROOT / 'theme/Xboard/assets/umi.js'),
                        '--user-output', str(temp / 'umi-native.js')], check=True, stdout=subprocess.PIPE)
        for actual, expected in [(temp / 'output/assets/index-v2bx-native.js', admin / 'assets/index-v2bx-native.js'),
                                 (temp / 'output/manifest.json', admin / 'manifest.json'),
                                 (temp / 'output/native-build.json', admin / 'native-build.json'),
                                 (temp / 'umi-native.js', ROOT / 'theme/Xboard/assets/umi-native.js')]:
            if actual.read_bytes() != expected.read_bytes():
                raise SystemExit('Native asset is not reproducible: ' + expected.name)
        bundle = (admin / 'assets/index-v2bx-native.js').read_text(encoding='utf-8')
        assert bundle.count('{type:"tsubasa",label:"tsubasa"}') == 1, 'tsubasa must be selectable in the node editor'
        assert bundle.count('tsubasa:"#0F766E"') == 1, 'tsubasa type color missing'
        assert 'if (!rqt.some(item => item.type === type)) rqt.push({type, label});' in bundle, 'protocol registration must be idempotent'
        assert 'if (!y5t.some(item => item.value === type)) y5t.push({value: type, label, color});' in bundle, 'protocol filter registration must be idempotent'
        assert 'function XBTsubasaEditor({value, onChange})' in bundle, 'tsubasa settings editor missing'
        node_table = bundle.split('const Z5t=', 1)[1].split('function Y5t(', 1)[0]
        assert 'title:"今日流量"' in node_table, 'node management traffic column must be labeled as daily usage'
        assert 'e.original.today_u||0' in node_table and 'e.original.today_d||0' in node_table, 'node management must use daily upload/download aggregates'
        assert 'e.original.transfer_enable' not in node_table, 'node management daily usage must not compare against lifetime quota'
        assert 'if(!await XBValidateNodeSubmit(x))return;const t=XBNodeSubmitPayload(x.getValues(),l);' in bundle, 'node submit must surface validation failures and build the correct payload'
        assert bundle.count('value:"cap",children:"Cap（本机自建）"') == 1, 'Cap provider missing or duplicated'
        assert bundle.count('Q.jsx(XBCapSettings,{configuration:a?.data?.safe})') == 1, 'Cap settings panel missing or duplicated'
        assert 'o.watch("captcha_enable")&&Q.jsxs(Q.Fragment,{children:[Q.jsx($y,{control:o.control,name:"captcha_type",' not in bundle, 'CAPTCHA provider must remain configurable while disabled'
        assert bundle.count('"wecom_daily_revenue"===e&&Q.jsx(XBWecomRevenueTest,') == 1, 'WeCom test action missing or duplicated'
        assert bundle.count('Q.jsx(XBUserBulkDeleteDialog,{userIds:bulkDeleteIds') == 1, 'Bulk delete dialog missing or duplicated'
        assert 'a>0&&Q.jsxs(Q.Fragment,{children:[Q.jsx(Zst,{}),Q.jsxs($st,{onSelect:()=>b(l)' in bundle, 'Bulk actions must use the selected-row count'
        assert 'Q.jsx($st,{onSelect:()=>setBulkDeleteIds(l)' in bundle, 'Bulk delete must snapshot selected IDs'
        assert 'await pT({scope:"selected",user_ids:v})' in bundle, 'Batch ban must submit only selected IDs'
        delete_dialog = bundle.split('function XBUserBulkDeleteDialog(', 1)[1]
        assert 'XBUserBulkDestroyApi({scope: "selected", user_ids: userIds})' in delete_dialog, 'Bulk deletion must submit only selected IDs'
        assert 'await refetch(' in delete_dialog and 'window.location' not in delete_dialog, 'Bulk deletion must refresh the list without reloading the admin'
        assert '/v2bx" style=' not in (ROOT / 'resources/views/admin.blade.php').read_text()
        assert 'href="/connections"' not in (ROOT / 'theme/Xboard/dashboard.blade.php').read_text()
        print('Native admin and user assets reproduce exactly; no separate application entry points.')

if __name__ == '__main__':
    main()
