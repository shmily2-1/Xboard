#!/usr/bin/env python3
"""Reproduce native admin additions from the exact original published bundle.

No dependency downloads. The caller supplies the pinned original dist directory.
Changes to upstream symbols or signatures fail before publishing any output.
"""
import argparse
import hashlib
import json
from pathlib import Path
import shutil
import tempfile

ROOT = Path(__file__).resolve().parents[1]
UPSTREAM_COMMIT = 'ef5f43da335092cbff8fdf0ad7ff9b4d92d7d0d7'

def write_text(path, text):
    with path.open('w', encoding='utf-8', newline='\n') as stream:
        stream.write(text)

def replace(text, before, after):
    if text.count(before) != 1:
        raise SystemExit('Upstream admin signature changed: ' + before[:95])
    return text.replace(before, after, 1)

def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--source', required=True, type=Path)
    parser.add_argument('--output', type=Path, default=ROOT / 'public/assets/admin')
    parser.add_argument('--user-source', type=Path)
    parser.add_argument('--user-output', type=Path, default=ROOT / 'theme/Xboard/assets/umi-native.js')
    args = parser.parse_args()
    manifest = json.loads((args.source / 'manifest.json').read_text())
    entry = manifest['index.html']['file']
    original = (args.source / entry).read_bytes()
    expected = 'f04f09a95bfdb04fa5132e336bf87c364d4e360cb95774872ff18eb69e9bcd77'
    if hashlib.sha256(original).hexdigest() != expected:
        raise SystemExit('Original admin bundle SHA256 does not match the reviewed version')
    text = original.decode('utf-8')
    # The pinned upstream protocol picker predates the locally supported tsubasa type.
    # Add it to the picker and color map so create/edit forms can reach XBNodeProtocol.
    text = replace(text, '{type:"anytls",label:"AnyTLS"}],sqt={',
                   '{type:"anytls",label:"AnyTLS"},{type:"tsubasa",label:"tsubasa"}],sqt={')
    text = replace(text, 'anytls:"#7E57C2"};', 'anytls:"#7E57C2",tsubasa:"#0F766E"};')
    # Node-management traffic is a daily usage snapshot, not lifetime node totals.
    text = replace(text,
                   'title:t("columns.traffic.title"),tooltip:t("columns.traffic.tooltip")',
                   'title:"今日流量"')
    text = replace(text,
                   'cell:({row:e})=>{const n=(e.original.u||0)+(e.original.d||0),i=e.original.transfer_enable??0,r=e.original.banned??!1,s=RS(n),o=RS(i);if(i<=0)return Q.jsx("div",{className:"text-sm text-muted-foreground",children:s});const a=Math.min(n/i*100,100);return Q.jsx(Zot,{delayDuration:100,children:Q.jsxs(Yot,{children:[Q.jsx(Xot,{children:Q.jsxs("div",{className:"flex items-center gap-2",children:[Q.jsx("div",{className:"h-1.5 w-12 rounded-full bg-secondary",children:Q.jsx("div",{className:Im("h-full rounded-full transition-all",r||a>90?"bg-destructive":"bg-primary"),style:{width:`${a}%`}})}),Q.jsx("span",{className:Im("text-xs tabular-nums text-muted-foreground",r&&"text-destructive"),children:s})]})}),Q.jsx(Qot,{side:"bottom",children:Q.jsxs("div",{className:"space-y-1 text-sm",children:[Q.jsxs("p",{children:[t("columns.traffic.used"),": ",s]}),Q.jsxs("p",{children:[t("columns.traffic.total"),": ",o]}),Q.jsxs("p",{children:[t("columns.traffic.percentage"),": ",a.toFixed(1),"%"]})]})})]})})}',
                   'cell:({row:e})=>{const n=e.original.today_u||0,i=e.original.today_d||0,r=n+i;return Q.jsxs("div",{className:"space-y-0.5 text-xs tabular-nums",children:[Q.jsx("div",{children:"↑ "+RS(n)}),Q.jsx("div",{children:"↓ "+RS(i)}),Q.jsx("div",{className:"font-medium",children:"合计 "+RS(r)})]})}')
    text = replace(text, 'protocol_settings:fy(hy()).default({}).nullable(),listen_address:',
                   'backend_profile:cy().optional().default("legacy"),protocol_settings:fy(hy()).default({}).nullable(),listen_address:')
    text = replace(text, 'protocol_settings:{},listen_address:"",machine_id:null,enabled:null}),[]),',
                   'backend_profile:"legacy",protocol_settings:{},listen_address:"",machine_id:null,enabled:null}),[]),')
    text = replace(text, 'Q.jsx(o5t,{serverType:l,value:w,onChange:L})',
                   'Q.jsx(XBNodeProtocol,{form:x,serverType:l,value:w,onChange:L})')
    text = replace(text, 'x.reset({...i,...o,transfer_enable_gb:n,protocol_settings:e})',
                   'x.reset({...i,...o,rate:String(o.rate??"1"),port:String(o.port??""),server_port:String(o.server_port??""),parent_id:String(o.parent_id??"0"),code:o.code??"",transfer_enable_gb:n,protocol_settings:e})')
    text = replace(text, 'className:"flex h-[75vh] min-h-[500px] flex-col",children:',
                   'className:"flex flex-col",style:{height:"min(75vh, calc(90vh - 180px))",minHeight:0},children:')
    text = replace(text,
                   'if(!l)return void gE.error(e("form.type.select_error"));const t=x.getValues(),n=parseFloat(t.transfer_enable_gb||"0"),i=n>0?Math.round(1024*n*1024*1024):0,{transfer_enable_gb:r,...s}=t;(await qL({...s,type:l,transfer_enable:i})).data&&(D(),gE.success(e("form.success")),h())',
                   'if(!l)return void gE.error(e("form.type.select_error"));if(!await XBValidateNodeSubmit(x))return;const t=XBNodeSubmitPayload(x.getValues(),l);(await qL(t)).data&&(D(),gE.success(e("form.success")),h())')
    text = replace(text, 'Q.jsx(R3t,{machineId:e.id,open:t,t:i})',
                   'Q.jsx(XBMachineInstall,{machineId:e.id,open:t,t:i})')
    # Preserve the original editor for non-managed nodes, including newly created nodes.
    dialog = 'Q.jsxs(ptt,{className:"max-w-xl gap-0 overflow-hidden p-0 sm:rounded-2xl",children:[Q.jsxs(mtt,'
    text = replace(text, dialog, 'o?.cf_managed?Q.jsx(XBCfConnectionEditor,{server:o,close:D,refetch:h},o.id):' + dialog)
    # Keep the local Cap provider inside the upstream security settings form.
    # Configuration remains visible while disabled; do not enable CAPTCHA here.
    text = replace(text, 'o.watch("captcha_enable")&&Q.jsxs(Q.Fragment,{children:[Q.jsx($y,{control:o.control,name:"captcha_type",',
                   'Q.jsxs(Q.Fragment,{children:[Q.jsx($y,{control:o.control,name:"captcha_type",')
    text = replace(text, 'Q.jsx(Lzt,{value:"turnstile",children:e("safe.form.captcha.type.options.turnstile")})',
                   'Q.jsx(Lzt,{value:"turnstile",children:e("safe.form.captcha.type.options.turnstile")}),Q.jsx(Lzt,{value:"cap",children:"Cap（本机自建）"})')
    text = replace(text, 'uT=e=>RL(`${sT}/user/destroy`,{id:e}),hT=',
                   'uT=e=>RL(`${sT}/user/destroy`,{id:e}),XBUserBulkDestroyApi=e=>RL(`${sT}/user/destroyBatch`,e),hT=')
    # Destructive actions only target selected rows. Mount confirmation dialogs
    # beside, not inside, the dropdown that unmounts when an item is selected.
    text = replace(text, '[v,b]=H.useState(!1),[y,x]=H.useState(!1),{isPluginEnabled:w}',
                   '[v,b]=H.useState([]),[y,x]=H.useState(!1),[bulkDeleteIds,setBulkDeleteIds]=H.useState([]),{isPluginEnabled:w}')
    ban_item = ('Q.jsxs($st,{onClick:()=>b(!0),className:"text-red-600 focus:text-red-600",children:[i("actions.batch_ban"),'
                'Q.jsx("span",{className:"selected"===c?"ml-2 animate-pulse font-mono text-[10px] opacity-80":"ml-2 font-mono text-[10px] opacity-80",children:u})]})')
    text = replace(text, 'Q.jsx(Zst,{}),' + ban_item,
                   'a>0&&Q.jsxs(Q.Fragment,{children:[Q.jsx(Zst,{}),'
                   + ban_item.replace('onClick:()=>b(!0)', 'onSelect:()=>b(l)')
                   + ',Q.jsx($st,{onSelect:()=>setBulkDeleteIds(l),className:"text-red-600 focus:text-red-600",children:"批量删除账号"})]})')
    text = replace(text, 'Q.jsx(l8t,{open:f,onOpenChange:_,table:e}),Q.jsx(lYt,',
                   'Q.jsx(l8t,{open:f,onOpenChange:_,table:e}),'
                   'Q.jsx(XBUserBulkDeleteDialog,{userIds:bulkDeleteIds,onClose:()=>setBulkDeleteIds([]),table:e,refetch:t}),Q.jsx(lYt,')
    text = replace(text, 'open:v,onOpenChange:b,children:Q.jsxs(hYt',
                   'open:v.length>0,onOpenChange:e=>{if(!e&&!y)b([])},children:Q.jsxs(hYt')
    text = replace(text, '"selected"===c?i("actions.confirm_ban.selected_description",`将对选中的 ${a} 个用户执行封禁`):i(s?"actions.confirm_ban.filtered_description":"actions.confirm_ban.all_description")',
                   'i("actions.confirm_ban.selected_description",{count:v.length,defaultValue:`将对选中的 ${v.length} 个用户执行封禁`})')
    text = replace(text, 'try{x(!0),await pT("selected"===c?{scope:c,user_ids:l}:"filtered"===c?{scope:c,filter:e.getState().columnFilters,sort:e.getState().sorting[0]?.id,sort_type:e.getState().sorting[0]?.desc?"DESC":"ASC"}:{scope:c})',
                   'if(y||!v.length)return;try{x(!0),await pT({scope:"selected",user_ids:v})')
    text = replace(text, 'finally{x(!1),b(!1)}', 'finally{x(!1),b([])}')
    text = replace(text, '"recaptcha"===o.watch("captcha_type")&&Q.jsxs(Q.Fragment,',
                   '"cap"===o.watch("captcha_type")&&Q.jsx(XBCapSettings,{configuration:a?.data?.safe}),"recaptcha"===o.watch("captcha_type")&&Q.jsxs(Q.Fragment,')
    # Add the report action only in this plugin's existing configuration dialog.
    text = replace(text, 'l&&Q.jsx(IYt,{form:d,config:l,namePrefix:"config"})',
                   'l&&Q.jsxs(Q.Fragment,{children:[Q.jsx(IYt,{form:d,config:l,namePrefix:"config"}),'
                   '"wecom_daily_revenue"===e&&Q.jsx(XBWecomRevenueTest,{saving:o,webhookChanged:!!d.watch("config.webhook_secret")})]})')
    # Append into the same ES module: the original root, router, auth and
    # design-system bindings are reused by the editable source component.
    text += '\n' + (ROOT / 'resources/js/admin-v2bx.js').read_text(encoding='utf-8').rstrip() + '\n'
    args.output.mkdir(parents=True, exist_ok=True)
    for name in ['assets', 'locales']:
        shutil.copytree(args.source / name, args.output / name, dirs_exist_ok=True)
    target = 'assets/index-v2bx-native.js'
    write_text(args.output / target, text)
    manifest['index.html']['file'] = target
    write_text(args.output / 'manifest.json', json.dumps(manifest, ensure_ascii=False, indent=2) + '\n')
    provenance = {'upstream_commit': UPSTREAM_COMMIT, 'upstream_entry': entry,
                  'upstream_sha256': expected, 'source_sha256': hashlib.sha256((ROOT / 'resources/js/admin-v2bx.js').read_text(encoding='utf-8').encode()).hexdigest(),
                  'output_sha256': hashlib.sha256((args.output / target).read_bytes()).hexdigest()}
    write_text(args.output / 'native-build.json', json.dumps(provenance, indent=2) + '\n')
    print(json.dumps(provenance, indent=2))
    if args.user_source:
        source = args.user_source.read_bytes()
        expected_user = '69ff1e68dd44b84f803e631367b6fc9dfd52e79d049067fa52cfa859031f20dc'
        if hashlib.sha256(source).hexdigest() != expected_user:
            raise SystemExit('Original user bundle SHA256 does not match')
        user = source.decode('utf-8')
        target_user = args.user_output
        write_text(target_user, user)
        print('Generated native user subscription controls:', hashlib.sha256(target_user.read_bytes()).hexdigest())

if __name__ == '__main__':
    main()
