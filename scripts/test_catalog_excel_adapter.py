import tempfile, unittest
from pathlib import Path
import openpyxl
from catalog_excel_adapter import convert, inspect, trade_rows, XlsSheet

class AdapterTest(unittest.TestCase):
    def test_auto_classification_and_explicit_warehouse_sum(self):
        with tempfile.TemporaryDirectory() as d:
            path=Path(d)/'input.xlsx';w=openpyxl.Workbook();s=w.active
            s.append(['Title','PN','Brand','Price','Stock A','Stock B'])
            s.append(['Ноутбук HP','0001','HP',1200,2,3])
            s.append(['Ноутбук HP','0002','HP',1200,2,None]);w.save(path)
            config={'sheet':'Sheet','header_row':1,'mapping':{'name':1,'sku':2,'brand':3,'price':4},'currency':'RUB','auto_classify':True,'stock_columns':[5,6]}
            rows=convert(path,config)
            self.assertEqual(['5','5',''],rows[0]['stock'])
            self.assertEqual('Ноутбуки',rows[0]['subcategory'])
            self.assertIn('invalid_stock',rows[1]['errors'])
            self.assertEqual('review',rows[1]['status'])
    def test_explicit_columns_preserve_identifiers_and_hold_formulas_and_missing_stock(self):
        with tempfile.TemporaryDirectory() as d:
            path=Path(d)/'input.xlsx';w=openpyxl.Workbook();s=w.active
            s.append(['Title','PN','Brand','Price','Stock']);s.append(['Windows','000123','Microsoft','1 234,50',5]);s.append(['Office','000124','Microsoft','=10+20',None]);w.save(path)
            config={'sheet':'Sheet','header_row':1,'mapping':{'name':1,'sku':2,'brand':3,'price':4,'availability':5,'stock_free':5},'currency':'RUB','section':'Программное обеспечение','subcategory':'Операционные системы'}
            rows=convert(path,config)
            self.assertEqual('000123',rows[0]['sku']);self.assertEqual('1234.50',rows[0]['price']);self.assertEqual('include',rows[0]['status'])
            self.assertEqual('review',rows[1]['status']);self.assertIn('formula_requires_values',rows[1]['errors']);self.assertIn('missing_stock',rows[1]['errors'])
            self.assertEqual(5,inspect(path)['sheets'][0]['columns'])
    def test_tradeonline_uses_manufacturer_code_and_ruble_price_without_zeroing_missing_stock(self):
        class Sheet:
            def iter_rows(self,min_row):return iter([['КОМПЛЕКТУЮЩИЕ ПК','','','Kingston','internal','000PN','Модуль памяти Kingston','1,23','120','2','','','','','','','','supplier-id'],
                ['КОМПЛЕКТУЮЩИЕ ПК','','','Kingston','internal2','OTHER','Модуль памяти Kingston','2','200','','','','','','','','','supplier2']])
        rows=trade_rows(Sheet());self.assertEqual('000PN',rows[0]['sku']);self.assertEqual('120.00',rows[0]['price']);self.assertEqual(['2','2',''],rows[0]['stock']);self.assertIn('missing_stock',rows[1]['errors']);self.assertEqual('supplier-id',rows[0]['supplier_id'])

if __name__=='__main__':unittest.main()
