#!/usr/bin/env python3
"""Independent, unbounded arithmetic for checking PHP's largest-remainder allocation and growth bounds."""
import subprocess
from pathlib import Path

project=Path(__file__).resolve().parents[1]
program="""define('AVTOM',true); require 'site/app/commerce/assortment.php';
while(($line=fgets(STDIN))!==false) {
    $v=array_map('intval',explode(' ',trim($line)));
    echo implode(' ',cm_proportion(...$v)),PHP_EOL;
}"""
s=65780065
def rand():
    global s
    s=s*48271%2147483647
    return s
cases=[]
for i in range(8000):
    n=rand()*rand()+1
    a=rand()*rand()+1
    w=rand()*rand()%n
    cases.append((a,w,n))
out=subprocess.check_output(['php','-r',program],input=''.join(f'{a} {w} {n}\n' for a,w,n in cases),text=True,cwd=project).splitlines()
assert len(out)==len(cases)
for (a,w,n),row in zip(cases,out):
    assert tuple(map(int,row.split()))==divmod(a*w,n),(a,w,n,row)
print('PASS',len(cases),'independent integer allocation checks')
