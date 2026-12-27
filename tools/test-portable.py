#!/usr/bin/env python3
"""Run formula and offline browser checks against the single file handed to the owner."""
import argparse
from pathlib import Path
from playwright.sync_api import sync_playwright

ap=argparse.ArgumentParser()
ap.add_argument('--file',type=Path,default=Path(__file__).resolve().parents[1]/'docs/AVTO-M-margin.html')
ap.add_argument('--shots',type=Path)
opt=ap.parse_args()
if opt.shots:opt.shots.mkdir(exist_ok=True,parents=True)
errors=[]
with sync_playwright() as tool:
    browser=tool.chromium.launch(args=['--no-sandbox'])
    p=browser.new_page(offline=True,viewport={'width':1440,'height':1100})
    p.on('pageerror',lambda exc: errors.append(str(exc)))
    p.on('request',lambda req:errors.append('network request') if req.url.startswith(('http:','https:')) else None)
    p.set_content(opt.file.read_text(encoding='utf-8'))
    p.set_default_timeout(4500)
    count=p.evaluate("""() => {
function testMargin(lab) {
  const ok=(a,n)=>{if(!a)throw Error(n);checks++;};
  let checks=0;
  function error(fn){let caught=false;try{fn()}catch(e){caught=true}ok(caught,'Expected error');}
  ok(lab.median([200,600,700])===600,'odd');
  ok(lab.median([100,99,100002,103])===102,'even');
  ok(lab.median([])===null,'missing');
  ok(lab.costOf([{qty:2,cost:'1 250,55'},{qty:1,cost:'0.90'}])===250200,'kit');
  ok(lab.parse('1 000 001,99','')===100000199,'narrow spaces');
  ['1,2.3','1,234','0..3','0x1d','3e2','10 00','-1','Infinity','123456789','10000000.01','','1-5'].forEach(x=>error(()=>lab.parse(x,'test')));
  error(()=>lab.costOf([{qty:1.5,cost:'2.5'}]));
  error(()=>lab.costOf([{qty:1,cost:'0'}]));
  error(()=>lab.costOf([{qty:5,cost:'9500000'}]));
  const empty={price:'',commission:0,acquiring:0,ads:0,logistics:0,other:0,returns:0,reverse:0};
  const base={packing:0,tax:0,target:0,step:1};
  error(()=>lab.quote(1000,base,{...empty,price:0}));
  error(()=>lab.quote(1000,{...base,step:0},empty));
  error(()=>lab.quote(1000,{...base,target:50},{...empty,commission:50}));
  error(()=>lab.quote(1000,base,{...empty,returns:100}));
  let s=716514;
  function next(b){s=s*48271%2147483647;return s%b;}
  const ceil=(a,b)=>Number((BigInt(a)+BigInt(b)-1n)/BigInt(b));
  for(let n=0;n<8200;n++){
    const rate=next(8501),target=next(9801-rate),cost=1+next(100000),fixed=next(60000);
    const back=next(8001),reverse=next(10000),step=[1,5,10,50,100][next(5)]*100;
    const full=cost+fixed+ceil(back*reverse,10000-back);
    const net=p=>p-full-ceil(p*rate,10000);
    const fits=p=>net(p)>=ceil(p*target,10000);
    let x=ceil(full*10000,10000-rate-target);while(!fits(x))x++;
    const p=Math.max(1,x+next(800)-110);
    const t=lab.quote(cost,{...base,target:target/100,step:step/100},{...empty,price:p/100,commission:rate/100,logistics:fixed/100,returns:back/100,reverse:reverse/100});
    ok(t.minimum===x,'floor '+n);
    ok(t.breakEven===ceil(full*10000,10000-rate),'zero '+n);
    ok(t.net===net(p),'profit '+n);
    ok(t.recommended%step===0&&fits(t.recommended)&&!fits(t.recommended-step),'recommended '+n);
    let allowed=0;
    if(fits(p))while(fits(p-allowed-1))allowed++;
    ok(t.allowance===allowed,'discount '+n);
    ok(ceil(p*t.discount,10000)<=t.allowance,'discount rounding '+n);
  }
  return checks;
}
      return testMargin(marginLab());
    }""")
    p.get_by_text('Добавить деталь в комплект',exact=True).click()
    kit=p.locator('#kit .part')
    assert kit.count()==2
    def fill(node,**data):
        for key,v in data.items():
            node.locator('input[name="'+key+'"]').fill(str(v))
    fill(kit.nth(0),qty=2,cost='250,25',sku='Условный пример · деталь 1')
    fill(kit.nth(1),qty=1,cost='99.50',sku='Условный пример · деталь 2')
    assert '600,00' in p.locator('#cost').inner_text()
    fill(p.locator('#common'),packing=15,tax=6,target=18,step=10)
    rows=p.locator('#shops section')
    for i in range(3):
        fill(rows.nth(i),price=['1200','1400','1600'][i],commission=12,acquiring=2,ads=0,logistics=110,other=0,returns=5,reverse=90)
    assert '1' in p.locator('#median').inner_text() and '400,00' in p.locator('#median').inner_text()
    assert 'Яндекс Маркет' in p.locator('#summary').inner_text()
    assert p.locator('#comparison tr').count()==3
    fill(rows.nth(2),price='')
    assert 'Ozon' in p.locator('#summary').inner_text()
    assert 'расчёт' in p.locator('#comparison tr').last.inner_text()
    fill(rows.nth(1),title='<em>Посчитать</em>')
    assert not p.locator('#comparison em').count()
    assert '<em>Посчитать</em>' in p.locator('#comparison').inner_text()
    fill(rows.nth(1),title='Ozon')
    p.locator('details summary').click()
    for color in ('dark','light'):
        p.emulate_media(color_scheme=color)
        for w in (320,375,390,430,620,744,768,880,1025,1200,1440):
            p.set_viewport_size({'width':w,'height':1000})
            assert p.evaluate("document.documentElement.scrollWidth<=innerWidth+1"),(color,w)
            if opt.shots and w in (390,1440):
                p.screenshot(path=opt.shots/f'{color}-{w}.png',full_page=True)
    p.emulate_media(media="print")
    assert p.pdf(format='A4',print_background=True).startswith(b'%PDF')
    p.emulate_media(media="screen")
    fill(rows.nth(1),returns=100)
    assert not rows.nth(1).locator('dd').count()
    kit.nth(1).get_by_role('button').click()
    assert kit.count()==1 and '500,50' in p.locator('#cost').inner_text()
    assert not errors,errors
    browser.close()
    print('PASS',count,'calculator assertions, 22 layouts, offline HTML, no network, print, changes and invalid input')
