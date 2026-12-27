// Valores en pesos mientras se escriben: borrar un dígito no puede dividir el valor por mil.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const runtime = fs.readFileSync(path.join(__dirname, '..', 'public/assets/js/admin-dashboard-runtime.js'), 'utf8').replace(/\r\n/g, '\n');
const take = name => {
  const start = runtime.indexOf(`    function ${name}(`);
  assert(start > 0, name);
  return runtime.slice(start, runtime.indexOf('\n    }\n', start) + 7);
};
const toasts = [];
const api = new Function('showToast', ['parseCotizacionOrderMoney', 'formatMaintenanceQuotePlainNumber', 'moneyTextWhileTyping', 'formatMaintenanceQuoteNumericInput'].map(take).join('\n')
  + '\nreturn { format: formatMaintenanceQuoteNumericInput };')((type, message) => toasts.push(message));
const typed = (value, event = { inputType: 'insertText' }, kind = 'money') => {
  const input = { value, getAttribute: () => kind };
  api.format(input, event);
  return input.value;
};

assert.equal(typed('250.00', { inputType: 'deleteContentBackward' }), '25.000');
assert.equal(typed('250.0', { inputType: 'deleteContentBackward' }), '2.500');
assert.equal(typed('25.0000'), '250.000');
assert.equal(typed(''), '');
assert.equal(typed('250.000,50', { inputType: 'insertFromPaste' }), '250.001');
assert.equal(typed('1.250.000', { inputType: 'insertFromPaste' }), '1.250.000');
assert.equal(toasts.length, 0);
typed('1,', { inputType: 'insertText', data: ',' }, 'number');
assert.equal(toasts.length, 1);
console.log('OK: valores en pesos mientras se escriben');
