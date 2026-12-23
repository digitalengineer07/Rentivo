// Run the real generator handlers with controllable response order.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync('website/admin/bill-generator.php','utf8').replace(/\r/g,'');
const fields = {};
const document = {getElementById(id) {
    return fields[id] ??= {value:'',defaultValue:'',style:{},textContent:'',removeAttribute(){}};
}};
const select = document.getElementById('renterSelect');
const pending = [];
const context = vm.createContext({document, window:{}, fetch:()=>new Promise(resolve=>pending.push(resolve)),
    showMsg(){}, calculateBill(){}, updateSteps(){}, updateMonthField(){},
    localStorage:{removeItem(){}},console});
function section(a,b) { return source.slice(source.indexOf(a),source.indexOf(b,source.indexOf(a))); }
vm.runInContext(`
    let cropper=null, croppedBlob=null, originalFile=null;
    ${section('let selectedRenterId','function updateSteps')}
    ${section('async function loadRenterInfo','function calculateBill')}
    ${section('function resetForm','\n        }\n') + '\n        }'}
`,context);
function load(id) {
    select.value=id;
    select.selectedIndex=0;
    select.options=[{dataset:{name:'Resident '+id,room:id}}];
    return context.loadRenterInfo();
}
function answer(reading) {
    pending.shift()({ok:true,json:async()=>({success:true,last_reading:reading,bill_month:'2025-01',fixed_rent:10000})});
}
(async()=>{
    const one=load('201');
    answer(200);
    await one;
    for (const id of ['currentReading','extraCharges','extraChargesDesc','meterScreenshot']) {
        document.getElementById(id).value='201-only';
    }
    vm.runInContext('originalFile={}; croppedBlob={}',context);
    const two=load('202');
    assert.equal(fields.currentReading.value,'');
    assert.equal(fields.extraCharges.value,'');
    assert.equal(fields.extraChargesDesc.value,'');
    assert.equal(fields.meterScreenshot.value,'');
    assert(vm.runInContext('!originalFile && !croppedBlob && !selectedRenterId',context));
    assert(fields.generateBtn.disabled);
    const three=load('203');
    pending.reverse();
    answer(300);
    await three;
    answer(202);
    await two;
    assert.equal(fields.previousReading.value,300);
    assert.equal(vm.runInContext('selectedRenterId',context),'203');
    assert(!fields.generateBtn.disabled);
    await load('');
    assert(vm.runInContext('!selectedRenterId',context));
    assert(fields.generateBtn.disabled);
    console.log('Resident switch, photo reset, out-of-order reading and empty selection passed');
})().catch(err=>{console.error(err);process.exitCode=1});
