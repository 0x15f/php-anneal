import json,math,statistics,hashlib,re,subprocess,datetime
from pathlib import Path
base=Path("/private/tmp/elide-formal-d936ad0-attempt1")
sha="d936ad04c4e7ace596630cd8e139c8b498ea43b9"
lock="3b8a4cbd9915230dd42334920c1733ffdf3a16f8"
ready_sha="7947ef788742c76628d4f09211bfb7a19e54e7db45cd82e0fd5738a5397214c2"
plan_sha="fae4f67a7d640fc601bf3642a38dbf51ac617d9636c0bfb631c99cf7a190da0b"
runner_sha="4f555b1573f0c574219b6c729e2a0155699c6e5f5abb97cfd41fdd3ac92fb462"
def digest(p):return hashlib.sha256(Path(p).read_bytes()).hexdigest()
def load(n):return json.loads((base/n).read_text())
def close(a,b,label):assert math.isclose(a,b,rel_tol=1e-12,abs_tol=1e-12),(label,a,b)
def stamp(s):return datetime.datetime.fromisoformat(s.replace("Z","+00:00"))
assert digest(base/"ready.json")==ready_sha and digest(base/"run.py")==runner_sha
r=load("ready.json");frozen=Path(r["frozen"])
assert r["commit"]==sha and r["format"]==81 and r["version"]=="0.1.0-alpha.2-dev"
matches={}
for n,h in r["files"].items():
 matches[n]=digest(frozen/n)==h
 assert matches[n],n
assert len(matches)==268
for key in ["startup_readiness","head_source_proof","runner"]:assert digest(r[key]["path"])==r[key]["sha256"],key
for n,h in r["startup_patches"].items():assert digest(base/n)==h
proof=load("head-source-proof.json");paths=proof["verified_exact_head_files"];assert len(paths)==234
raw=subprocess.check_output(["git","cat-file","--batch"],input="".join(sha+":"+p+"\n" for p in paths).encode());pos=0
for n in paths:
 end=raw.index(b"\n",pos);header=raw[pos:end].split();assert header[1]==b"blob"
 size=int(header[2]);blob=raw[end+1:end+1+size];pos=end+1+size+1
 assert (frozen/n).read_bytes()==blob,n
plan=subprocess.check_output(["git","show",lock+":docs/experiments/elide-60-confirmation-d936ad0-plan.md"])
assert hashlib.sha256(plan).hexdigest()==plan_sha
assert subprocess.check_output(["git","diff","--name-only",sha,lock,"--","src","benchmarks","composer.json"]).strip()==b""
for n in ["application.php","http.php"]:
 original=subprocess.check_output(["git","show",sha+":benchmarks/"+n])
 assert hashlib.sha256(original).hexdigest()==r["canonical_harness_sha256"][n]
 assert digest(frozen/"benchmarks"/n)==r["patched_harness_sha256"][n]
for n in ["kernel.err","socket.err"]:assert (base/n).stat().st_size==0,n
k=load("kernel.json");s=load("socket.json");ex=load("execution.json")
assert len(ex)==2 and [x["stage"] for x in ex]==["kernel","socket"]
for e in ex:
 assert e["exit"]==0 and e["correctness_valid"] is True
 assert e["raw_sha256"]==digest(base/(e["stage"]+".json"))
 assert stamp(e["started"])<stamp(e["ended"])
assert stamp(ex[0]["ended"])<=stamp(ex[1]["started"])
assert stamp("2026-12-12T09:35:41Z")<stamp(ex[0]["started"])
flags={"opcache.enable_cli":"1","opcache.file_update_protection":"0","opcache.jit":"tracing","opcache.jit_buffer_size":"64M"}
expected_owners=set(load("startup-readiness.json")["formal_startup"]["frozen_elide_owners"])
def rowcheck(q,requests):
 assert q["mode"] in ["native","stock"] and q["requests"]==requests
 assert q["php"]=="8.4.7" and q["laravel"]=="v13.46.0"
 assert q["runtime_flags"]==flags and q["opcache"] is True and q["jit"] is True
 assert math.isfinite(q["throughput"]) and q["throughput"]>0
 assert re.fullmatch("[a-f0-9]{64}",q["response_hash"])
 assert 0<q["p50_us"]<=q["p95_us"]<=q["p99_us"]
 f=q["formal_startup"];owners=f["frozen_elide_owners"]
 if owners==[]:owners={}
 assert isinstance(owners,dict)
 for n,h in owners.items():
  assert n.startswith("Elide\\") and not n.startswith("Elide\\Generated\\")
  assert r["files"]["src/"+n[6:].replace("\\","/")+".php"]==h,(n,h)
 if q["mode"]=="stock":
  for n in ["constructor_ready","method_ready","graph_ready","validation_success_ready","validation_results_ready"]:assert q[n] is True,(n,q[n])
  assert f["callback_ready"] is True and f["validation_paths5_ready"] is True and f["method_case_count"]==8
  assert expected_owners<=set(owners)
def calc(ratios,critical):
 assert len(ratios)==20
 logs=[math.log(x) for x in ratios];mean=math.fsum(logs)/20
 variance=math.fsum((x-mean)**2 for x in logs)/19;sd=math.sqrt(variance)
 lower=math.exp(mean-critical*sd/math.sqrt(20))
 return {"pair_count":20,"sample_count":40,"ratios":ratios,"mean_log_ratio":mean,"log_sample_variance_denominator":19,
 "log_sample_sd":sd,"critical_value":critical,"geometric_mean_ratio":math.exp(mean),"one_sided_95_lower_bound":lower,
 "required_ratio":1.60,"criterion_60_percent_passed":lower>=1.60,"pair_ratio_min":min(ratios),"pair_ratio_max":max(ratios)}
metrics=["throughput","p50_us","p95_us","p99_us","setup_ms","activation_ms","cold_request_ms","cold_start_ms","php_peak_mib","rss_peak_mib","opcache_mib","di_transient_ns","di_nested_ns","di_root_build_ns","di_singleton_ns"]
def medians(rows):
 out={}
 for mode in ["native","stock"]:
  out[mode]={}
  for m in metrics:
   values=[q[m] for q in rows if q["mode"]==mode and isinstance(q.get(m),(float,int))]
   if values:out[mode][m]=statistics.median(values)
 return out
assert k["smoke"] is False and k["cached_graphs"] is True and k["graphs"] is True
assert k["assignment_graphs"] is False and k["resolution"] is False and k["trials"]==20 and k["requests_per_process"]==18000
kr=k["samples"];assert len(kr)==40
for q in kr:rowcheck(q,18000)
assert len({q["response_hash"] for q in kr})==1
ratios=[]
for i in range(20):
 pair=kr[2*i:2*i+2];order=["native","stock"] if i%2==0 else ["stock","native"]
 assert [q["mode"] for q in pair]==order and all(q["trial"]==i+1 for q in pair)
 by={q["mode"]:q for q in pair};ratios.append(by["stock"]["throughput"]/by["native"]["throughput"])
kernel=calc(ratios,1.7291328);c=k["confirmation"]
assert c["mode"]=="stock" and c["pair_count"]==20 and len(c["pairs"])==20
for i,p in enumerate(c["pairs"]):
 assert p["trial"]==i+1 and p["order"]==(["native","stock"] if i%2==0 else ["stock","native"])
 close(p["throughput_ratio"],ratios[i],"kernel pair")
for field,target in [("geometric_mean_throughput_ratio","geometric_mean_ratio"),("mean_log_throughput_ratio","mean_log_ratio"),("log_ratio_sample_standard_deviation","log_sample_sd"),("throughput_ratio_lower_bound","one_sided_95_lower_bound")]:close(c[field],kernel[target],field)
assert c["student_t_degrees_of_freedom"]==19 and c["student_t_critical_value"]==1.7291328
assert c["confidence_sidedness"]=="one-sided" and c["confidence_level"]==0.95
assert c["required_throughput_ratio"]==1.30 and c["accepted"]==(kernel["one_sided_95_lower_bound"]>=1.30)
kernel["response_hash"]=kr[0]["response_hash"];kernel["verified_measured_cycles"]=sum(q["requests"] for q in kr);assert kernel["verified_measured_cycles"]==720000
kernel["medians_of_process_metrics"]=medians(kr)
assert s["smoke"] is False and s["diagnostics"] is False and s["php"]=="8.4.7"
assert s["options"]=={"mode":"stock","pairs":20,"requests":20000,"concurrency":8,"warmup":256}
assert set(s["raw"])=={"native","stock"} and all(len(v)==20 for v in s["raw"].values())
sr=[q for rows in s["raw"].values() for q in rows]
for q in sr:
 rowcheck(q,20000);assert q["internal_warmup_requests"]==1024
 assert q["client_diagnostics"] is None and not q["server_diagnostics"]
 assert q["elapsed_ms"]>0;close(q["throughput"],q["requests"]*1000/q["elapsed_ms"],"socket elapsed")
assert len({q["response_hash"] for q in sr})==1
order=s["execution_order"];assert len(order)==40
ratios=[];previous_end=None
for i in range(20):
 n=s["raw"]["native"][i];p=s["raw"]["stock"][i];assert n["pair"]==i and p["pair"]==i
 expected=["native","stock"] if i%2==0 else ["stock","native"];ratios.append(p["throughput"]/n["throughput"])
 for position,mode in enumerate(expected):
  q=s["raw"][mode][i];entry=order[i*2+position]
  assert q["mode"]==mode and q["order"]==position
  assert entry["pair"]==i and entry["mode"]==mode and entry["order"]==position
  assert q["started_at_utc"]==entry["started_at_utc"] and q["ended_at_utc"]==entry["ended_at_utc"]
  start,end=stamp(q["started_at_utc"]),stamp(q["ended_at_utc"]);assert start<end
  if previous_end is not None:assert previous_end<=start
  previous_end=end
  assert stamp(ex[1]["started"])<=start<end<=stamp(ex[1]["ended"])
socket=calc(ratios,1.96);assert len(s["paired_throughput_ratios"])==20
for a,b in zip(s["paired_throughput_ratios"],ratios):close(a,b,"socket pair")
close(s["geometric_mean_ratio"],socket["geometric_mean_ratio"],"socket GM")
close(s["conservative_lower_bound"],socket["one_sided_95_lower_bound"],"socket lower")
assert s["confidence"]=={"level":0.95,"sidedness":"one-sided","critical_value":1.96,"minimum_pairs":10,"required_throughput_ratio":1.30,"required_throughput_ratio_60_percent":1.60}
assert s["accepted_30_percent"]==(socket["one_sided_95_lower_bound"]>=1.30)
assert s["accepted_60_percent"]==socket["criterion_60_percent_passed"]
socket["response_hash"]=sr[0]["response_hash"];socket["verified_measured_responses"]=sum(q["requests"] for q in sr);assert socket["verified_measured_responses"]==800000
socket["medians_of_worker_metrics"]=medians(sr);socket["actual_worker_start_utc"]=order[0]["started_at_utc"];socket["actual_worker_end_utc"]=order[-1]["ended_at_utc"]
socket["required_lower_bound_shortfall"]=max(0,1.60-socket["one_sided_95_lower_bound"])
source={"candidate_commit":sha,"lock_commit":lock,"locked_plan_sha256":plan_sha,"ready_sha256":ready_sha,"runner_sha256":runner_sha,"frozen_input_count":268,"all_frozen_inputs_match":all(matches.values()),"frozen_file_matches":matches,"exact_git_blob_file_count":234,"all_git_blob_files_exact":True,"canonical_and_patched_harness_hashes_match":True,"lock_source_diff_empty":True}
(base/"independent-source-postproof.json").write_text(json.dumps(source,indent=2)+"\n")
report={"auditor":"independent checkpoint_ci agent","derived_from":"all raw process/worker samples; author summary not read or used","candidate_commit":sha,"lock_commit":lock,"locked_plan_sha256":plan_sha,"ready_sha256":ready_sha,"runner_sha256":runner_sha,"source_postproof":"independent-source-postproof.json",
"checks":{"all_268_frozen_inputs_unchanged":True,"all_234_git_blob_files_exact":True,"both_stages_terminal_zero":True,"stderr_files_empty":True,"fixed_counts_and_AB_BA_order":True,"all_80_runtime_and_readiness_checks":True,"all_response_hashes_match_within_stage":True,"no_exploration_samples_pooled":True,"all_reported_ratios_and_statistics_match":True,"socket_throughput_matches_elapsed_time":True},
"raw_sha256":{"kernel":digest(base/"kernel.json"),"socket":digest(base/"socket.json")},"execution":ex,"kernel":kernel,"socket":socket,"overall_required_socket_60_percent_criterion_passed":socket["criterion_60_percent_passed"],"scope":"same public synthetic workload; custom persistent single PHP worker over loopback HTTP/1.1; not FPM/Octane or universal application performance"}
report["audited_at_utc"]=datetime.datetime.now(datetime.timezone.utc).isoformat()
report["auditor_script_sha256"]=digest(__file__)
(base/"independent-audit.json").write_text(json.dumps(report,indent=2)+"\n")
print(json.dumps({"audit_file":str(base/"independent-audit.json"),"source_postproof":str(base/"independent-source-postproof.json"),"kernel_gm":kernel["geometric_mean_ratio"],"kernel_lower":kernel["one_sided_95_lower_bound"],"kernel_60_pass":kernel["criterion_60_percent_passed"],"socket_gm":socket["geometric_mean_ratio"],"socket_lower":socket["one_sided_95_lower_bound"],"socket_60_pass":socket["criterion_60_percent_passed"],"socket_shortfall_ratio":socket["required_lower_bound_shortfall"],"kernel_cycles":720000,"socket_responses":800000,"all_correctness_and_source_checks":True},indent=2))

