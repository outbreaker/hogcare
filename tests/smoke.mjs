import assert from 'node:assert';
import { readFileSync } from 'node:fs';
const app=readFileSync('src/App.tsx','utf8');
assert.match(app,/Demo e\.V\./);
console.log('smoke ok');
