"""Read untrusted XLSX as data. No formulas are evaluated; explicit mapping only."""
import argparse, json, sys
from pathlib import Path
import openpyxl
import catalog_preview as base

sys.path.insert(0,str(Path(__file__).resolve().parent.parent/'.tools/catalog-python'))

class XlsSheet:
    def __init__(self,s): self.s=s;self.title=s.name;self.max_row=s.nrows;self.max_column=s.ncols
    def iter_rows(self,min_row=1,max_row=None,max_col=None,values_only=True):
        for i in range(min_row-1,min(max_row or self.max_row,self.max_row)):
            yield self.s.row_values(i)[:max_col or self.max_column]

class XlsBook:
    def __init__(self,path):
        import xlrd
        self.w=xlrd.open_workbook(path,on_demand=True);self.worksheets=[XlsSheet(self.w.sheet_by_index(i)) for i in range(self.w.nsheets)]
    def __getitem__(self,key): return next(s for s in self.worksheets if s.title==key)
    def close(self): self.w.release_resources()

def load(path,data_only=False):
    with open(path,'rb') as f: magic=f.read(8)
    return XlsBook(path) if magic==bytes.fromhex('D0CF11E0A1B11AE1') else openpyxl.load_workbook(path,read_only=True,data_only=data_only)

TRADE_HEADERS=['Раздел1','Раздел2','Раздел3','Бренд','Артикул','Код','Наименование','Цена, USD','Цена, руб','Склад Москва','Транзит Москва','Кол. в упаковке','Объем, куб.м','Вес, КГ','EAN','Гарантия, мес','Заказ','Код']

def trade_rows(s):
    records=[]
    for n,cells in enumerate(s.iter_rows(min_row=2),2):
        v=[base.clean(x) for x in cells]
        if not any(v): continue
        status,section,sub,rule=base.classify(v[0],v[6]);errors=[];price=base.price_value(v[8].replace(' ', '').replace(',','.'))
        if not price: errors.append('invalid_price')
        if not v[3]: errors.append('missing_brand')
        if not v[5]: errors.append('missing_pn')
        if not v[9]: errors.append('missing_stock')
        records.append(dict(row=n,name=v[6],brand=v[3],sku=v[5],source_category=' / '.join(v[:3]),status=status,
            section=section,subcategory=sub,rule=rule,errors=errors,price=price,currency='RUB',stock=[v[9],v[9],v[10]],
            key=base.identity(v[3],v[5],v[6]),raw=v,supplier_id=v[17],supplier_data={'internal_article':v[4],'manufacturer_code':v[5],'supplier_id':v[17],'EAN':v[14],'price_usd':v[7],'package_quantity':v[11]}))
    base.analyse(records,[]);return records

def inspect(path):
    w=load(path,data_only=True)
    try:
        if len(w.worksheets)==1:
            s=w.worksheets[0]
            if s.max_row<=50001 and s.max_column==18 and [base.clean(v) for v in next(s.iter_rows())]==TRADE_HEADERS:
                return {'profile':'tradeonline-18','records':trade_rows(s)}
        return {'sheets':[{'name':s.title,'rows':s.max_row,'columns':s.max_column,
            'sample':[[base.clean(v)[:160] for v in row] for row in s.iter_rows(min_row=1,max_row=min(s.max_row,15),max_col=min(s.max_column,60),values_only=True)]} for s in w.worksheets[:20]]}
    finally: w.close()

def convert(path, config):
    w=load(path,data_only=False)
    try:
        s=w[config['sheet']]
        if s.max_row>50015 or s.max_column>60: raise ValueError('Лист превышает 50000 товаров или 60 колонок')
        mapping=config['mapping']; result=[]
        for number,cells in enumerate(s.iter_rows(min_row=config['header_row']+1,values_only=True),config['header_row']+1):
            if not any(v is not None for v in cells): continue
            get=lambda key: base.clean(cells[mapping[key]-1]) if key in mapping and mapping[key] is not None and 0 < mapping[key] <= len(cells) else ''
            errors=[]
            name,brand,sku=get('name'),get('brand') or config.get('brand',''),get('sku')
            price=base.price_value(get('price').replace(' ','').replace(',','.'))
            currency=(get('currency') or config.get('currency','')).upper()
            if currency in ['РУБ','РУБ.','₽']: currency='RUB'
            stock=[get('availability'),get('stock_free'),get('stock_transit')]
            if config.get('stock_columns'):
                import re
                values=[base.clean(cells[i-1]) if 0 < i <= len(cells) else '' for i in config['stock_columns']]
                if all(re.fullmatch(r'\d+', v) for v in values):
                    stock[:2]=[str(sum(map(int, values)))]*2
                else:
                    stock[:2]=['',''];errors.append('invalid_stock')
            if not name: errors.append('missing_name')
            if not sku: errors.append('missing_pn')
            if not brand: errors.append('missing_brand')
            if not price: errors.append('invalid_price')
            if currency!='RUB': errors.append('unsupported_currency')
            # Missing stock is never silently interpreted as zero.
            if not stock[0] or not stock[1]: errors.append('missing_stock')
            import re
            if any(v and not re.fullmatch(r'(?:>\s*)?\d+',v) for v in stock): errors.append('invalid_stock')
            if any(str(v).startswith('=') for v in [get(k) for k in mapping]): errors.append('formula_requires_values')
            if config.get('auto_classify'):
                status,section,subcategory,rule=base.classify(get('category'),name)
            else:
                status,section,subcategory,rule='include',config['section'],config['subcategory'],'explicit-excel-mapping'
            result.append(dict(row=number,name=name or '(без названия)',brand=brand,sku=sku,price=price,currency=currency,
                stock=stock,source_category=get('category') or section,status='review' if errors else status,
                section=section,subcategory=subcategory,rule=rule,errors=errors,
                raw=[],key=base.identity(brand,sku,name)))
        if len(result)>50000: raise ValueError('Больше 50000 товаров')
        base.analyse(result,[])
        return result
    finally: w.close()

if __name__=='__main__':
    p=argparse.ArgumentParser();p.add_argument('mode',choices=['inspect','convert']);p.add_argument('source');p.add_argument('output');p.add_argument('--config')
    a=p.parse_args()
    try:
        result=inspect(a.source) if a.mode=='inspect' else convert(a.source,json.loads(Path(a.config).read_text(encoding='utf-8')))
        Path(a.output).write_text(json.dumps(result,ensure_ascii=False,default=str),encoding='utf-8')
    except Exception as e:
        print(str(e),file=sys.stderr);sys.exit(1)
