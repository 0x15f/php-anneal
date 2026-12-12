import pathlib,json,subprocess,hashlib,sys,datetime
base=pathlib.Path(__file__).resolve().parent
ready=json.loads((base/'ready.json').read_text())
for stage in ['kernel','socket']:
    for suffix in ['json','err']:
        if pathlib.Path(ready['outputs'][stage][suffix]).exists(): raise RuntimeError('Attempt output already exists')
for name,digest in ready['files'].items():
    if hashlib.sha256((pathlib.Path(ready['frozen'])/name).read_bytes()).hexdigest()!=digest: raise RuntimeError('Frozen input changed: '+name)
log=[]
for stage in ['kernel','socket']:
    started=datetime.datetime.now(datetime.timezone.utc).isoformat()
    print(stage.upper()+' START '+started,flush=True)
    with open(ready['outputs'][stage]['json'],'x') as out,open(ready['outputs'][stage]['err'],'x') as err:
        result=subprocess.run(ready['commands'][stage],stdout=out,stderr=err)
    item={'stage':stage,'started':started,'ended':datetime.datetime.now(datetime.timezone.utc).isoformat(),'exit':result.returncode}
    log.append(item);(base/'execution.json').write_text(json.dumps(log,indent=2))
    if pathlib.Path(ready['outputs'][stage]['err']).read_text(): raise RuntimeError(stage+' stderr nonempty; retained')
    if result.returncode: raise RuntimeError(stage+' correctness/crash stop; raw outputs retained')
    data=json.load(open(ready['outputs'][stage]['json']))
    rows=data['samples'] if stage=='kernel' else [r for rr in data['raw'].values() for r in rr]
    assert len(rows)==40
    flags={'opcache.enable_cli':'1','opcache.file_update_protection':'0','opcache.jit':'tracing','opcache.jit_buffer_size':'64M'}
    for row in rows:
        assert row['runtime_flags']==flags and row['opcache'] and row['jit']
        assert row['php']=='8.4.7' and row['laravel']=='v13.46.0'
        if row['mode']=='stock':
            proof=row['formal_startup']
            assert row['constructor_ready'] and row['method_ready'] and row['graph_ready']
            assert proof['callback_ready'] and proof['validation_paths5_ready'] and proof['method_case_count']==8
            assert proof['frozen_elide_owners']
    assert len({row['response_hash'] for row in rows})==1
    if stage=='kernel': assert data['trials']==20 and data['requests_per_process']==18000
    else: assert data['options']=={'mode':'stock','pairs':20,'requests':20000,'concurrency':8,'warmup':256}
    item['correctness_valid']=True;item['raw_sha256']=hashlib.sha256(pathlib.Path(ready['outputs'][stage]['json']).read_bytes()).hexdigest()
    (base/'execution.json').write_text(json.dumps(log,indent=2))
    print(stage.upper()+' TERMINAL 0; correctness validated',flush=True)
print('BOTH STAGES COMPLETE; results retained',flush=True)
