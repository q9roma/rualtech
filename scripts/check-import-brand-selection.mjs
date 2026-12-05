import assert from 'node:assert/strict';
import { includedBrands, toggleIncludedBrand } from '../resources/js/lib/catalog-brand-selection.ts';
const brands=['ASUS','Microsoft','Samsung'];
assert.deepEqual(includedBrands(brands,[]),brands);
assert.deepEqual(toggleIncludedBrand(brands,[],'Microsoft'),['ASUS','Samsung']);
assert.deepEqual(toggleIncludedBrand(brands,['ASUS','Samsung'],'Microsoft'),[]);
assert.equal(toggleIncludedBrand(brands,['Microsoft'],'Microsoft'),null);
assert.deepEqual(toggleIncludedBrand(brands,['Microsoft'],'ASUS'),['Microsoft','ASUS']);
assert.equal(toggleIncludedBrand(brands,[],'Unknown'),null);
assert.deepEqual(includedBrands([],[]),[]);
assert.equal(toggleIncludedBrand(['Microsoft'],[],'Microsoft'),null);


assert.deepEqual(includedBrands(['Microsoft'],['Dell','Microsoft']),['Microsoft']);
assert.deepEqual(includedBrands([],['Dell']),[]);

console.log('Brand selection: 10 assertions passed.');
