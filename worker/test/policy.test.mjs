import {expect,it} from 'vitest'
import {classify,reserved} from '../src/policy'
import {validate} from '../src/map'
import {BUILD, KID,now} from '../src/protocol'

const route={site:'2',base:'/fr/',plugin:'1.12',host:'example.test',action:'/fr/run/',cp:'/fr/admin/'}
const map=()=>({
  ...route,protocol:1,build:BUILD,kid:KID,issued:now(),validUntil:now()+60,
  cookies:{session:'CraftSessionId',identity:'id',days:30,minutes:30,consent:[]},
  policy:'a'.repeat(64),tests:{3:{labels:['control','variant2'],cookie:'_abtestcraft_2_example',
    code:'0123456789ab',g:'f'.repeat(32),updated:'6b2540da'}},paths:{'/fr/':'3'}
})
it('accepts a site root and non-contiguous active labels',()=>{
  expect(validate(map(),route).paths['/fr/']).toBe('3')
})
it.each([
  {site:'3'},{host:'other.test'},{base:'/'},{plugin:'older'},{build:'older'},{kid:'2'},
  {validUntil:0},{issued:now()+20},{issued:now()-70,validUntil:now()-10},
  {paths:{'/fr/example':'5'}},{paths:{'/other':'3'}},{paths:{'/fr/x?y':'3'}},
  {paths:Object.fromEntries(Array.from({length:2001},(_,i)=>['/fr/'+i,'3']))}
])('declines mismatched, expired or ambiguous map %#',diff=>{
  expect(()=>validate({...map(),...diff},route)).toThrow()
})
it.each(['control-u','variant4','unknown','control\n'])('declines unlisted label %s',label=>{
  const data = map()
  data.tests[3].labels.push(label)
  expect(()=>validate(data,route)).toThrow()
})
it.each(['/x/%255f%255fabtestcraft-1','/fr/?__abtc=x','/__ABTESTCRAFT-x','/x?p=__abtestcraft-1',
  '/x/%25252525255f%25252525255fabtc','/%-x/%255F%255Fabtc','/x%zz/%5f%5fABTC'])(
  'reserves transport spellings %s',path=>expect(reserved(new URL(path,'https://example.test'))).toBe(true))
// R39 R-2: these file names reached the server before the Worker was added. They still must.
it.each(['/assets/20%25-off.png','/assets/50%25%20off.png','/assets/100%.png','/assets/%zz.png','/fr/caf%C3%A9'])(
  'passes a literal percent sign through %s',path=>expect(reserved(new URL(path,'https://example.test'))).toBe(false))
it('sends missing navigation information and duplicate or aliased consent evidence to PHP',()=>{
  const url = new URL('https://example.test/fr/')
  const h={'User-Agent':'Mozilla/5.0','Accept':'text/html','Sec-Fetch-Dest':'document','Sec-Fetch-Mode':'navigate',
    Cookie:'_abtestcraft_on=1; _abtestcraft_vk=opaque; _abtestcraft_vid=12345678-1234-1234-1234-123456789abc'}
  const input = headers=>classify(new Request(url,{headers}),url)
  expect(input(h)).toBeTruthy()
  for (const name of Object.keys(h)) {
    const omit={...h}
    delete omit[name]
    expect(input(omit)).toBeUndefined()
  }
  for (const tail of ['x=1; x=2','x.y=a; x_y=b','x[]=1','_abtestcraft_consent=0','_abtestcraft_form=1']) {
    expect(input({...h,Cookie:h.Cookie+'; '+tail})).toBeUndefined()
  }
})
