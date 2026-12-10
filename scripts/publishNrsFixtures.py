"""Synchronise adapter-generated fixtures into public docs; run nrs_ubl_unit.php first."""
import csv, json, re
from pathlib import Path
ROOT=Path(__file__).resolve().parents[2]
B=ROOT/'backend'; F=ROOT/'frontend'; P=F/'public/docs'
fixtures={p.stem:json.loads(p.read_text()) for p in (B/'tests/generated_fixtures').glob('*.json')}
assert len(fixtures)==12
complete=fixtures['complete_reference']
by_irn={v['irn']:v for v in fixtures.values()}
def dump(v): return json.dumps(v,indent=2,ensure_ascii=False)+'\n'
for key,value in fixtures.items():
    for version in ['1.2','1.1']:
        dest=P/'sample-payloads'/f'digitalinvoice-{key.replace("_","-")}-v{version}.json'
        if version=='1.2' or dest.exists(): dest.write_text(dump(value))
for p in [B/'schemas/nrs-ubl-v1.2.schema.json',B/'schemas/nrs-ubl-v1.1-local.schema.json',P/'digitalinvoice-nrs-invoice-schema-v1.2.json',P/'digitalinvoice-nrs-invoice-schema-v1.1.json']:
    schema=json.loads(p.read_text()); schema['examples']=[complete]; p.write_text(dump(schema))
# Field paths in the mapping follow dot and [] notation; choose the first populated match.
def lookup(obj,path):
    if not path: return obj
    head,*tail=path.split('.',1); rest=tail[0] if tail else ''
    array=head.endswith('[]'); key=head[:-2] if array else head
    if not isinstance(obj,dict) or key not in obj: return None
    value=obj[key]
    if array and rest:
        for item in value:
            found=lookup(item,rest)
            if found is not None:return found
        return None
    return lookup(value,rest) if rest else value
for p in [B/'schemas/NRS-UBL-FIELD-MAPPING.csv',P/'digitalinvoice-field-mapping-v1.2.csv',P/'digitalinvoice-field-mapping-v1.1.csv']:
    with p.open(newline='') as f: rows=list(csv.reader(f))
    for row in rows[1:]:
        value=lookup(complete,row[0]);
        if value is not None: row[-1]=json.dumps(value,ensure_ascii=False,separators=(',',':')) if isinstance(value,(dict,list,bool)) else str(value)
    with p.open('w',newline='') as f: csv.writer(f,lineterminator='\n').writerows(rows)
# Synchronise full NRS bodies, ERP creates (server-assigned IDs omitted), and nested downloads.
# Preserve short response formats and other non-invoice examples.
def refresh(value):
    if not isinstance(value,dict): return value
    if 'invoice_line' in value:
        if value.get('irn') in by_irn: return by_irn[value['irn']]
        number=value.get('invoice_number')
        match=next((p for p in fixtures.values() if p['irn'].split('-')[0]==number),None)
        if match is not None:
            return {'invoice_number':number, **{k:v for k,v in match.items() if k not in ('irn','business_id')}}
    if isinstance(value.get('data'),dict) and isinstance(value['data'].get('invoice'),dict):
        value['data']['invoice']=refresh(value['data']['invoice'])
    return value
for p in [F/'src/content/docs/api.md',F/'src/content/docs/data-structure.md']:
    text=p.read_text()
    def block(m):
        try: value=json.loads(m.group(1))
        except ValueError:return m.group(0)
        before=json.dumps(value,sort_keys=True)
        value=refresh(value)
        if json.dumps(value,sort_keys=True)!=before:
            return '```json\n'+dump(value)+'```'
        return m.group(0)
    p.write_text(re.sub(r'```json\n(.*?)\n```',block,text,flags=re.S))
