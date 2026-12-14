import test from 'node:test';
import assert from 'node:assert/strict';
import {loadDishDetailData} from '../src/pages/Menu/dishDetailData.js';
const selected = {dish_id:31,dish_name:'Wonton soup',is_active:true};
const api = overrides => ({getAll:async()=>({data:[{dish_id:1},selected]}),getDishTypes:async()=>({data:[]}),getDetail:async()=>({data:selected}),...overrides});
test('selected dish still loads when the secondary menu and types fail',async()=>{
 const result=await loadDishDetailData('31',api({getAll:async()=>{throw new Error('list failed');},getDishTypes:async()=>{throw new Error('types failed');}}));
 assert.deepEqual(result.dishes,[selected]); assert.deepEqual(result.types,[]);
});
test('detail is included even if the earlier menu snapshot did not yet contain the new dish',async()=>{
 const result=await loadDishDetailData('31',api({getAll:async()=>({data:[{dish_id:1}]})}));
 assert.deepEqual(result.dishes.find(d=>String(d.dish_id)==='31'),selected);
});
test('a stale menu card cannot bypass a 404 from the current detail endpoint',async()=>{
 const error={response:{status:404}};
 await assert.rejects(loadDishDetailData('31',api({getDetail:async()=>{throw error;}})),e=>e===error);
});
test('the selected detail replaces an older menu snapshot without duplicating it',async()=>{
 const result=await loadDishDetailData('31',api({getAll:async()=>({data:{data:[{dish_id:31,dish_name:'Old name'}]}})}));
 assert.deepEqual(result.dishes,[selected]);
});
