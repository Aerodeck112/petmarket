"""Construieste lotul Dona VET pentru importatorul site-ului: batch.json + imagini WebP (1000 px si 400 px).

Utilizare: python3 -I tools/catalog/build_donavet_batch.py <folder pachet Dona VET dezarhivat> database/seeders/data/batches/donavet-2026-12
Apoi: Catalog → Loturi furnizori (sau php artisan petmarket:import-batch donavet-2026-12 --dry-run)."""
import json, re, sys, unicodedata
from pathlib import Path
from PIL import Image

src = Path(sys.argv[1]).resolve()
out = Path(sys.argv[2]).resolve()
(out / 'images').mkdir(parents=True, exist_ok=True)
items = json.loads((src / '01_import_draft.json').read_text(encoding='utf-8'))

def norm(s):
    return unicodedata.normalize('NFKD', s).encode('ascii', 'ignore').decode().lower()

DOG, CAT = 'caini', 'pisici'
H = {
    'mono': ['hrana/caini-hrana/hrana-monoproteica', 'hrana/pisici-hrana/hrana-monoproteica-pisici-hrana',
             'hrana/caini-hrana/hrana-umeda-caini-hrana', 'hrana/pisici-hrana/hrana-umeda-pisici-hrana'],
    'derma_wd': ['diete-2/suport-dermatologic-hipoalergenic/caini-suport-dermatologic-hipoalergenic/umeda-caini-suport-dermatologic-hipoalergenic'],
    'entero_wd': ['diete-2/suport-digestiv/caini-suport-digestiv/umeda-caini-suport-digestiv',
                  'diete-2/convalescenta-recovery/caini-convalescenta-recovery/umeda-caini-convalescenta-recovery'],
    'epato_wd': ['diete-2/suport-hepatic/caini-suport-hepatic/umeda-caini-suport-hepatic'],
    'direne_wd': ['diete-2/suport-renal/caini-suport-renal/umeda-caini-suport-renal'],
}
OTC = {
    'renal': {DOG: 'otc/afectiuni-renale/caine', CAT: 'otc/afectiuni-renale/pisica'},
    'digest': {DOG: 'otc/afectiuni-digestive/caine-afectiuni-digestive', CAT: 'otc/afectiuni-digestive/pisica-afectiuni-digestive'},
    'urinar': {DOG: 'otc/afectiuni-urinare/caine-afectiuni-urinare', CAT: 'otc/afectiuni-urinare/pisica-afectiuni-urinare'},
    'artic': {DOG: 'otc/afectiuni-osteo-articulare/caine-afectiuni-osteo-articulare', CAT: 'otc/afectiuni-osteo-articulare/pisica-afectiuni-osteo-articulare'},
    'paraz': {DOG: 'otc/antiparazitare-otc/caini-externe', CAT: 'otc/antiparazitare-otc/pisici-externe'},
    'igiena': {DOG: 'igiena/caini-igiena', CAT: 'igiena/pisici-igiena'},
}
BRANDS = {'DRN': 'DRN', 'ICF': 'ICF', 'VetAria+': 'Antibiotice Iași'}
# Produse care exista deja pe site (verificat manual, 15.12.2026): nu se importa si nu se modifica.
EXISTING = {
    'V00090': 'vetaria-hepatic-caini-talie-mica-si-pisici-30-capsule-twist-off',
    'V00091': 'vetaria-hepatic-caini-de-talie-medie-si-mare-30-capsule-twist-off',
    'V00001': 'vetaria-renal-caini-si-pisici-30-capsule-twist-off',
}

def species(x):
    s = norm(x['species_source'] or '')
    if not s:
        t = norm(x['description_text'][:1500])
        s = ('caini ' if re.search(r'\bcain', t) else '') + ('pisici' if 'pisic' in t else '')
    out = [k for k, pat in ((DOG, r'\bcain'), (CAT, r'pisic')) if re.search(pat, s)]
    return out or [DOG, CAT]

def per(kind, sp):
    return [OTC[kind][s] for s in sp]

def categories(x, sp):
    n = norm(x['name'])
    if n.startswith('solo '):
        return H['mono']
    for key, paths in (('derma wd', 'derma_wd'), ('enterofilus wd', 'entero_wd'), ('epato wd', 'epato_wd'), ('direne wd', 'direne_wd')):
        if n.startswith(key):
            return H[paths]
    if n.startswith('direne'):
        return per('renal', sp)
    if n.startswith(('dia-tab', 'stomeck', 'enterofilus')) or 'probiotic' in n:
        return per('digest', sp)
    if n.startswith('epato') or 'hepatic' in n:
        return ['otc/afectiuni-hepatice']
    if 'renal' in n:
        return per('renal', sp)
    if n.startswith('uryvet') or 'urinar' in n:
        return per('urinar', sp)
    if 'articulatii' in n:
        return per('artic', sp)
    if 'imunitate' in n:
        return ['otc/vitamine-suplimente']
    if n.startswith('linkskin') and 'spray' not in n or 'piele si blana' in n:
        return ['otc/afectiuni-dermatologice/tablete-capsule']
    if n.startswith(('stomodine',)):
        return ['otc/afectiuni-stomatologice']
    if n.startswith('iryplus'):
        return ['otc/afectiuni-oftalmice']
    if n.startswith('desecto'):
        return per('paraz', sp)
    if re.search(r'\boto|otic|tris nac', n):
        return ['otc/afectiuni-dermatologice/otice'] + per('igiena', sp)
    return ['otc/afectiuni-dermatologice'] + per('igiena', sp)

def notes(x):
    n = []
    m = re.search(r'doar carne de (\w+)', norm(x['description_text']))
    if m and m.group(1)[:3] not in norm(x['name']) and m.group(1) not in ('pui',):
        n.append(f'Descrierea spune „doar carne de {m.group(1)}”, dar numele produsului indică alt tip de carne: verifică textul la furnizor.')
    return n + list(x.get('review_notes') or [])

def webp(path, target, size):
    im = Image.open(path)
    im = im.convert('RGBA')
    bg = Image.new('RGB', im.size, 'white')
    bg.paste(im, mask=im.split()[3])
    bg.thumbnail((size, size), Image.LANCZOS)
    bg.save(target, 'WEBP', quality=82, method=6)
    return bg.size

rows = []
for x in sorted(items, key=lambda i: i['publish_order']):
    sp = species(x)
    imgs = []
    for i, rel in enumerate([x['image']] + [r for r in x['images'] if r != x['image']]):
        p = (src / rel).resolve()
        assert p.is_relative_to(src) and p.is_file(), rel
        name = x['sku'] + ('' if i == 0 else f'-{i + 1}')
        w, h = webp(p, out / 'images' / f'{name}.webp', 1000)
        webp(p, out / 'images' / f'{name}-400.webp', 400)
        imgs.append({'file': f'images/{name}.webp', 'width': w, 'height': h})
    rows.append({
        'sku': x['sku'], 'publish_order': x['publish_order'], 'name': x['name'].strip(), 'slug': x['slug'],
        'brand': BRANDS[x['supplier_group']], 'categories': categories(x, sp), 'species': sp,
        'short_description': x['short_description'], 'description_html': x['description_html'],
        'seo_title': x['seo_title'], 'seo_description': x['seo_description'],
        'price_gross': x['sale_price_gross'], 'vat_pct': x['vat_pct'], 'images': imgs,
        'existing_slug': EXISTING.get(x['sku']), 'notes': notes(x),
    })

batch = {
    'id': 'donavet-2026-12', 'title': 'Dona VET – ICF, DRN, VetAria+ (decembrie 2026)', 'supplier': 'Dona VET',
    'created': '2026-12-15',
    'pricing': 'Preț de listă fără TVA × 1,15 (adaos) × (1 + TVA), rotunjit în jos la ban; TVA din lista furnizorului, pe produs.',
    'not_included': {'verificari': 22, 'blocate_medicamente': 6, 'backlog_cercetare': 809, 'randuri_excluse': 474},
    'items': rows,
}
(out / 'batch.json').write_text(json.dumps(batch, ensure_ascii=False, indent=1), encoding='utf-8')
print(len(rows), 'produse;', sum(len(r['images']) for r in rows), 'imagini;', sum(1 for r in rows if r['existing_slug']), 'existente;', sum(1 for r in rows if r['notes']), 'cu note')
for r in rows:
    if r['notes']: print(' ', r['sku'], r['name'], r['notes'])
