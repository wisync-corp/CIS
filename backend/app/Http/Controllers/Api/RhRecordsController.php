<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\Permissions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Schema;

final class RhRecordsController extends Controller
{
    private const KINDS=['contratos','adendas','ferias','indemnizacoes','prestacoes'];
    private const REVIEWED=['contratos','adendas','ferias'];
    private const MONEY=['required','numeric','min:0','max:9999999999','decimal:0,2'];

    private function gate(Request $r): void
    {
        Permissions::require($r->user(),'definicoes');
        abort_unless(Schema::hasTable('cis_rh_record_audit'),503,'Esta funcionalidade ainda não está activada. Contacte o suporte técnico.');
    }

    public function registrationOptions(Request $r)
    {
        $this->gate($r);
        $this->registrationAvailable();
        return response()->json([
            'branches'=>DB::table('cis_branches')->where('activo',true)->orderBy('nome')->get(['id','nome']),
            'departments'=>DB::table('cis_rh_departments')->orderBy('name')->get(['id','branch_id','name']),
            'contract_types'=>Schema::hasTable('cis_rh_contract_types')
                ? DB::table('cis_rh_contract_types')->where('active',true)->orderBy('name')->pluck('name') : [],
        ])->header('Cache-Control','no-store, private');
    }

    public function createDepartment(Request $r)
    {
        $this->gate($r);
        $this->registrationAvailable();
        $data=$r->validate(['branch_id'=>['required','integer'],'name'=>['required','string','max:120']]);
        try {
            $id=DB::transaction(function () use ($data,$r) {
                $this->registrationBranch((int)$data['branch_id']);
                return DB::table('cis_rh_departments')->insertGetId($data+[
                    'created_by'=>$r->user()->id,'created_at'=>now(),'updated_at'=>now(),
                ]);
            },3);
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            abort(422,'Já existe um departamento com esse nome neste balcão.');
        }
        return response()->json(['id'=>$id],201);
    }

    private function registrationAvailable(): void
    {
        abort_unless(Schema::hasColumn('cis_rh_employees','branch_id'),503,
            'Esta funcionalidade ainda não está activada. Contacte o suporte técnico.');
    }

    private function registrationBranch(int $id): object
    {
        $branch=DB::table('cis_branches')->where('id',$id)->where('activo',true)->lockForUpdate()->first();
        abort_unless($branch,422,'Seleccione um balcão activo previamente cadastrado no CIS.');
        return $branch;
    }

    private function registrationDepartment(?int $id,int $branch): ?object
    {
        if ($id===null) return null;
        $department=DB::table('cis_rh_departments')->where('id',$id)->where('branch_id',$branch)->first();
        abort_unless($department,422,'O departamento seleccionado não pertence ao balcão.');
        return $department;
    }

    private function nextEmployeeCode(): string
    {
        $sequence=DB::table('cis_rh_employee_sequence')->where('id',1);
        $number=(int)$sequence->lockForUpdate()->value('next_number');
        do {
            $code=str_pad((string)$number++,3,'0',STR_PAD_LEFT);
        } while (DB::table('cis_rh_employees')->where('code',$code)->exists());
        $sequence->update(['next_number'=>$number]);
        return $code;
    }

    public function monthlyMap(Request $r)
    {
        $this->gate($r);
        $data=$r->validate([
            'month'=>['required','date_format:Y-m'],
            'kind'=>['required','in:ferias,indemnizacoes'],
        ]);
        $start=$data['month'].'-01';
        $end=\Carbon\CarbonImmutable::parse($start)->endOfMonth()->toDateString();
        $query=DB::table('cis_rh_records as r')->join('cis_rh_employees as e','e.id','=','r.employee_id');
        if ($data['kind']==='ferias') {
            $year=(int)substr($start,0,4);
            $calendars=Schema::hasTable('cis_rh_holiday_calendars')
                ? DB::table('cis_rh_holiday_calendars')->where('year',$year)->orderByDesc('id')->get()
                    ->unique('company')->keyBy('company')
                : collect();
            $items=$query->where('r.kind','ferias')->where('r.reference_date','<=',$end)
                ->where('r.details->end','>=',$start)->orderBy('r.reference_date')->orderBy('e.name')->orderBy('r.id')
                ->get(['r.id','r.reference_date','r.details','r.review_status','e.code','e.name','e.company'])
                ->map(function ($row) use ($calendars,$start,$end) {
                    $details=json_decode($row->details,true,512,JSON_THROW_ON_ERROR);
                    $from=max($start,$row->reference_date);
                    $to=min($end,$details['end']);
                    $calendar=$calendars->get($row->company)??$calendars->get('');
                    $holidays=$calendar?collect(json_decode($calendar->holidays,true,512,JSON_THROW_ON_ERROR))
                        ->pluck('date')->filter(fn ($date)=>$date>=$from&&$date<=$to)->unique()->values()->all():[];
                    $calendarDays=(int)\Carbon\CarbonImmutable::parse($from)->diffInDays(\Carbon\CarbonImmutable::parse($to))+1;
                    return ['id'=>$row->id,'code'=>$row->code,'name'=>$row->name,'start'=>$row->reference_date,
                        'end'=>$details['end'],'status'=>$row->review_status??'pendente','calendar_days'=>$calendarDays,
                        'holidays'=>$holidays,'leave_days'=>$calendar?$calendarDays-count($holidays):null];
                });
        } else {
            $items=$query->join('cis_rh_records as p','p.id','=','r.parent_id')
                ->where('r.kind','prestacoes')->where('p.kind','indemnizacoes')
                ->where(function ($q) use ($start,$end) {
                    $q->whereBetween('r.reference_date',[$start,$end])
                        ->orWhereBetween('r.details->paid_on',[$start,$end]);
                })->orderBy('r.reference_date')->orderBy('r.id')
                ->get(['r.id','r.parent_id','r.reference_date','r.details','e.code','e.name','p.details as plan_details'])
                ->map(function ($row) {
                    $details=json_decode($row->details,true,512,JSON_THROW_ON_ERROR);
                    return ['id'=>$row->id,'plan'=>$row->parent_id,'code'=>$row->code,'name'=>$row->name,
                        'cancelled'=>isset(json_decode($row->plan_details,true,512,JSON_THROW_ON_ERROR)['cancelled_at']),
                        'due'=>$row->reference_date,'amount_cents'=>(int)round((float)$details['amount']*100),
                        'paid_on'=>$details['paid_on']??null,'payment_reference'=>$details['payment_reference']??null];
                });
        }
        return response()->json(['items'=>$items])->header('Cache-Control','no-store, private');
    }

    public function index(Request $r)
    {
        $this->gate($r);
        $filters=$r->validate([
            'kind'=>['nullable','in:'.implode(',',self::KINDS)],
            'q'=>['nullable','string','max:160'],
        ]);
        $query=DB::table('cis_rh_employees');
        $search=$filters['q']??'';
        if ($search!=='') {
            $query->where(fn ($q)=>$q->where('name','like','%'.$search.'%')->orWhere('code','like','%'.$search.'%'));
        }
        $withProfile=Schema::hasColumn('cis_rh_employees','profile_encrypted');
        $employees=$query->orderBy('name')->orderBy('id')->paginate(25,['id','name','code','company','category','admission','status',...($withProfile?['profile_encrypted']:[])]);
        $branches=collect();$departments=collect();
        if (Schema::hasColumn('cis_rh_employees','branch_id')) {
            $ids=$employees->pluck('id');
            $branches=DB::table('cis_rh_employees as e')->join('cis_branches as b','b.id','=','e.branch_id')
                ->whereIn('e.id',$ids)->pluck('b.nome','e.id');
            $departments=DB::table('cis_rh_employees as e')->join('cis_rh_departments as d','d.id','=','e.department_id')
                ->whereIn('e.id',$ids)->pluck('d.name','e.id');
        }
        // Resumo da ficha para a lista (sem dados sensíveis): departamento, profissão, contacto e preenchimento.
        $employees->through(function ($employee) use ($withProfile,$branches,$departments) {
            $employee->branch_name=$branches[$employee->id]??null;
            $profile=[];
            if ($withProfile && $employee->profile_encrypted) {
                try { $profile=json_decode(Crypt::decryptString($employee->profile_encrypted),true,512,JSON_THROW_ON_ERROR)?:[]; } catch (\Throwable) { $profile=[]; }
            }
            unset($employee->profile_encrypted);
            $keys=['short_name','sex','birth','civil','nationality','birthplace','dependents','document_type','document_number','issued','expiry','issue_place','nuit','inss',
                'phone','email','locality','district','postal','bank','bank_code','account','company_account','establishment','profession','contract_type',
                'professional_status','retirement','departure','departure_reason','pay_regime','base_salary','contribute'];
            $filled=count(array_filter($keys,fn ($k)=>isset($profile[$k]) && trim((string)$profile[$k])!==''));
            $employee->resumo=['departamento'=>$departments[$employee->id]??($profile['department']??null),'profissao'=>$profile['profession']??null,
                'telefone'=>$profile['phone']??null,'documento_validade'=>$profile['expiry']??null,
                'preenchidos'=>$filled,'campos'=>count($keys)];
            return $employee;
        });
        if (Permissions::can($r->user(),'utilizadores') && Schema::hasTable('cis_rh_user_links')) {
            $links=DB::table('cis_rh_user_links as l')->join('users as u','u.id','=','l.user_id')
                ->whereIn('l.employee_id',$employees->pluck('id'))
                ->get(['l.employee_id','u.id','u.name','u.email','u.active'])->keyBy('employee_id');
            $employees->through(function ($employee) use ($links) {
                $employee->user=$links[$employee->id]??null;
                return $employee;
            });
        }
        $records=null;
        if (isset($filters['kind'])) {
            $records=DB::table('cis_rh_records as r')->join('cis_rh_employees as e','e.id','=','r.employee_id')
                ->where('r.kind',$filters['kind'])
                ->when($search!=='',fn ($q)=>$q->where(fn ($match)=>$match
                    ->where('e.name','like','%'.$search.'%')->orWhere('e.code','like','%'.$search.'%')))
                ->orderByDesc('r.reference_date')->orderByDesc('r.id')
                ->paginate(25,['r.id','r.employee_id','r.parent_id','r.reference_date','r.details','r.review_status','r.revision','r.decision_note','e.name','e.company','e.code'])
                ->through(function ($row) {
                    $row->details=json_decode($row->details,true,512,JSON_THROW_ON_ERROR);
                    return $row;
                });
        }
        if (($filters['kind']??null)==='prestacoes' && $records) {
            $cancelled=DB::table('cis_rh_records')->whereIn('id',$records->pluck('parent_id'))
                ->whereNotNull('details->cancelled_at')->pluck('id')->all();
            $records->through(function ($row) use ($cancelled) {
                $row->cancelled=in_array($row->parent_id,$cancelled);
                return $row;
            });
        }
        if (($filters['kind']??null)==='indemnizacoes' && $records) {
            $parts=DB::table('cis_rh_records')->where('kind','prestacoes')->whereIn('parent_id',$records->pluck('id'))
                ->orderBy('reference_date')->orderBy('id')->get(['id','parent_id','reference_date','revision','details'])->groupBy('parent_id');
            $records->through(function ($row) use ($parts) {
                $planned=0;$paid=0;$list=[];
                foreach ($parts->get($row->id,collect()) as $part) {
                    $details=json_decode($part->details,true,512,JSON_THROW_ON_ERROR);
                    $amount=(int)round((float)$details['amount']*100);
                    $planned+=$amount;
                    if (isset($details['paid_on'])) $paid+=$amount;
                    // Prestações do plano para a lista (abrir o plano e registar pagamentos sem mudar de página).
                    $list[]=['id'=>(int)$part->id,'reference_date'=>$part->reference_date,'revision'=>(int)$part->revision,'details'=>$details];
                }
                $row->payment_totals=['planned'=>$planned,'paid'=>$paid,
                    'balance'=>(int)round((float)$row->details['amount']*100)-$paid];
                $row->installments=$list;
                return $row;
            });
        }
        $indemnity=null;
        if (($filters['kind']??null)==='indemnizacoes') {
            // Resumo de todas as indemnizações (não só da página): planeado, pago, saldo, vencidas e a vencer este mês.
            $today=now('Africa/Maputo')->toDateString();$month=substr($today,0,7);
            $cents=fn ($d)=>(int)round((float)(json_decode($d,true,512,JSON_THROW_ON_ERROR)['amount']??0)*100);
            $parents=DB::table('cis_rh_records')->where('kind','indemnizacoes')->whereNull('details->cancelled_at')->get(['id','details']);
            $all=DB::table('cis_rh_records')->where('kind','prestacoes')->whereIn('parent_id',$parents->pluck('id'))->get(['parent_id','reference_date','details']);
            $indemnity=['total'=>$parents->count(),'liquidadas'=>0,'planeado'=>0,'pago'=>0,'saldo'=>0,
                'vencidas'=>['n'=>0,'valor'=>0],'este_mes'=>['n'=>0,'valor'=>0]];
            $paidBy=[];
            foreach ($all as $p) {
                $d=json_decode($p->details,true,512,JSON_THROW_ON_ERROR);$v=(int)round((float)($d['amount']??0)*100);
                if (isset($d['paid_on'])) { $indemnity['pago']+=$v; $paidBy[$p->parent_id]=($paidBy[$p->parent_id]??0)+$v; continue; }
                if ($p->reference_date<$today) { $indemnity['vencidas']['n']++; $indemnity['vencidas']['valor']+=$v; }
                elseif (substr($p->reference_date,0,7)===$month) { $indemnity['este_mes']['n']++; $indemnity['este_mes']['valor']+=$v; }
            }
            foreach ($parents as $p) {
                $v=$cents($p->details);$indemnity['planeado']+=$v;
                if ($v-($paidBy[$p->id]??0)<=0) $indemnity['liquidadas']++;
            }
            $indemnity['saldo']=$indemnity['planeado']-$indemnity['pago'];
        }
        return response()->json(['employees'=>$employees,'records'=>$records,'indemnity_summary'=>$indemnity,'totals'=>[
            'colaboradores'=>DB::table('cis_rh_employees')->count(),
            'colaboradores_activos'=>DB::table('cis_rh_employees')->where('status','activo')->count(),
            ...DB::table('cis_rh_records')->selectRaw('kind, COUNT(*) AS total')->groupBy('kind')->pluck('total','kind')->all(),
        ]])->header('Cache-Control','no-store, private');
    }

    public function parents(Request $r)
    {
        $this->gate($r);
        $d=$r->validate(['employee_id'=>['required','integer'],'kind'=>['required','in:contratos,indemnizacoes']]);
        return response()->json(DB::table('cis_rh_records')->where('employee_id',$d['employee_id'])
            ->where('kind',$d['kind'])->when($d['kind']==='indemnizacoes',fn ($q)=>$q->whereNull('details->cancelled_at'))->orderByDesc('reference_date')->get(['id','reference_date']));
    }

    private function employeeData(Request $r,bool $editing=false): array
    {
        $d=$r->validate([
            'branch_id'=>[$editing?'sometimes':'required','integer','min:1'],
            'department_id'=>['sometimes','nullable','integer','min:1'],
            'company'=>['prohibited'],'code'=>['prohibited'],
            'name'=>['required','string','max:160'],'category'=>['nullable','string','max:80'],
            'admission'=>['required','date_format:Y-m-d'],'status'=>['required','in:activo,inactivo'],
            'profile'=>['sometimes','array:short_name,sex,birth,civil,nationality,birthplace,dependents,document_type,document_number,issued,expiry,issue_place,nuit,inss,phone,email,locality,district,postal,bank,bank_code,account,company_account,establishment,department,profession,contract_type,professional_status,retirement,departure,departure_reason,pay_regime,base_salary,contribute,leave_opening_date,leave_opening_days,leave_opening_reason'],
            'profile.short_name'=>['nullable','string','max:60'],
            'profile.sex'=>['nullable','in:Masculino,Feminino'],
            'profile.birth'=>['nullable','date_format:Y-m-d','before_or_equal:today'],
            'profile.civil'=>['nullable','string','max:120'],
            'profile.nationality'=>['nullable','string','max:120'],
            'profile.birthplace'=>['nullable','string','max:80'],
            'profile.dependents'=>['nullable','integer','min:0','max:100'],
            'profile.document_type'=>['nullable','string','max:120'],
            'profile.document_number'=>['nullable','string','max:30'],
            'profile.issued'=>['nullable','date_format:Y-m-d'],
            'profile.expiry'=>['nullable','date_format:Y-m-d','after_or_equal:profile.issued'],
            'profile.issue_place'=>['nullable','string','max:80'],
            'profile.nuit'=>['nullable','regex:/^\d{9}$/D'],
            'profile.inss'=>['nullable','string','max:30'],
            'profile.phone'=>['nullable','regex:/^\+?[\d\s]{7,16}$/D'],
            'profile.email'=>['nullable','email:rfc','max:160'],
            'profile.locality'=>['nullable','string','max:120'],
            'profile.district'=>['nullable','string','max:120'],
            'profile.postal'=>['nullable','string','max:20'],
            'profile.bank'=>['nullable','string','max:120'],
            'profile.bank_code'=>['nullable','string','max:20'],
            'profile.account'=>['nullable','string','max:40'],
            'profile.company_account'=>['nullable','string','max:40'],
            'profile.establishment'=>['nullable','string','max:20'],
            'profile.department'=>['nullable','string','max:120'],
            'profile.profession'=>['nullable','string','max:120'],
            'profile.contract_type'=>['nullable','string','max:120'],
            'profile.professional_status'=>['nullable','string','max:120'],
            'profile.retirement'=>['nullable','string','max:120'],
            'profile.departure'=>['nullable','date_format:Y-m-d','after_or_equal:admission'],
            'profile.leave_opening_date'=>['nullable','required_with:profile.leave_opening_days,profile.leave_opening_reason','date_format:Y-m-d','after_or_equal:admission','before_or_equal:'.now('Africa/Maputo')->toDateString()],
            'profile.leave_opening_days'=>['nullable','required_with:profile.leave_opening_date,profile.leave_opening_reason','integer','min:0','max:366'],
            'profile.leave_opening_reason'=>['nullable','required_with:profile.leave_opening_date,profile.leave_opening_days','string','max:255'],
            'profile.departure_reason'=>['nullable','string','max:120'],
            'profile.pay_regime'=>['nullable','in:Mensal,Hora,Diário'],
            'profile.base_salary'=>['nullable','numeric','min:0','max:9999999999','decimal:0,2'],
            'profile.contribute'=>['nullable','in:Sim,Não'],
            'revision'=>[$editing?'required':'prohibited','integer','min:1'],
        ]);
        unset($d['company'],$d['code']);
        $d['category']=$d['category']??'';
        if (isset($d['profile']['pay_regime'])&&$d['profile']['pay_regime']!=='Mensal') $d['profile']['base_salary']=null;
        return $d;
    }

    private function profileAvailable(): void
    {
        abort_unless(Schema::hasColumn('cis_rh_employees','profile_encrypted'),503,'Esta funcionalidade ainda não está activada. Contacte o suporte técnico.');
    }

    public function employee(Request $r)
    {
        $this->gate($r);
        $this->registrationAvailable();
        $d=$this->employeeData($r);
        $this->profileAvailable();
        $id=DB::transaction(function () use ($d,$r) {
            $branch=$this->registrationBranch((int)$d['branch_id']);
            $department=$this->registrationDepartment($d['department_id']??null,(int)$branch->id);
            $profile=$d['profile']??[];
            $profile['department']=$department?->name;
            $row=array_diff_key($d,['profile'=>true])+[
                'company'=>$branch->codigo,'code'=>$this->nextEmployeeCode(),
                'created_at'=>now(),'updated_at'=>now(),
            ];
            $id=DB::table('cis_rh_employees')->insertGetId($row+[
                'profile_encrypted'=>Crypt::encryptString(json_encode($profile,JSON_THROW_ON_ERROR)),
            ]);
            $this->audit($r,$id,null,'colaborador_criado',$row+['campos_ficha'=>array_keys($profile)]);
            $this->auditLeaveOpening($r,$id,[],$profile);
            return $id;
        },3);
        return response()->json(['id'=>$id],201);
    }

    private function auditLeaveOpening(Request $r,int $employee,array $old,array $profile): void
    {
        $before=['date'=>$old['leave_opening_date']??null,'days'=>isset($old['leave_opening_days'])?(int)$old['leave_opening_days']:null,
            'reason'=>$old['leave_opening_reason']??null];
        $after=['date'=>$profile['leave_opening_date']??null,'days'=>isset($profile['leave_opening_days'])?(int)$profile['leave_opening_days']:null,
            'reason'=>$profile['leave_opening_reason']??null];
        if ($before===$after) return;
        Permissions::require($r->user(),'utilizadores');
        abort_if($after['date']===null,422,'Para rectificar o saldo de abertura, indique a data, os dias e a justificação.');
        $this->audit($r,$employee,null,'saldo_abertura_ferias',['anterior'=>$before,'novo'=>$after]);
    }


    private function leaveBalance(object $employee,array $profile,?object $candidate=null): array
    {
        $cut=$profile['leave_opening_date']??null;
        if (!$cut || !isset($profile['leave_opening_days'])) return ['status'=>'Sem saldo de abertura validado.'];
        $today=now('Africa/Maputo')->toDateString();
        $admission=\Carbon\CarbonImmutable::parse($employee->admission);
        $through=\Carbon\CarbonImmutable::parse(min($today,$profile['departure']??$today));
        $contract=DB::table('cis_rh_records')->where('employee_id',$employee->id)->where('kind','contratos')
            ->where('review_status','aprovado')->where('reference_date','<=',$employee->admission)
            ->orderByDesc('reference_date')->orderByDesc('id')->first();
        if (!$contract) return ['status'=>'Falta o contrato inicial aprovado para apurar o direito.'];
        $end=json_decode($contract->details,true,512,JSON_THROW_ON_ERROR)['end']??null;
        $short=$end && $end>$admission->addMonthsNoOverflow(3)->toDateString() && $end<$admission->addYearNoOverflow()->toDateString();
        if ($end && $end<$admission->addYearNoOverflow()->toDateString() && !$short) {
            return ['status'=>'Confirme o direito aplicável ao contrato inicial de curta duração.'];
        }
        if (!Schema::hasTable('cis_rh_parameters') || !Schema::hasTable('cis_rh_holiday_calendars')) {
            return ['status'=>'Instale as definições e os calendários de RH.'];
        }
        $modes=DB::table('cis_rh_parameters')->where('code','FERIAS_MODO_AQUISICAO')->where('scope','global')
            ->orderByDesc('effective_from')->orderByDesc('id')->get();
        $acquired=0.0;
        if ($short) {
            $through=$through->min(\Carbon\CarbonImmutable::parse($end));
            for ($month=1;$month<12;$month++) {
                $credit=$admission->addMonthsNoOverflow($month);
                if ($credit>$through) break;
                if ($credit->toDateString()>$cut) $acquired++;
            }
        } else {
            for ($year=0;$admission->addYearsNoOverflow($year)<=$through;$year++) {
                $cycle=$admission->addYearsNoOverflow($year);
                $cycleDate=$cycle->toDateString();
                $mode=$modes->first(fn ($m)=>$m->effective_from<=$cycleDate&&(!$m->effective_to||$m->effective_to>=$cycleDate));
                $entitlement=$year===0?12:30;
                if (($mode->value??'mensal')==='anual') {
                    if ($cycleDate>$cut) $acquired+=$entitlement;
                    continue;
                }
                for ($month=1;$month<=12;$month++) {
                    $credit=$admission->addMonthsNoOverflow($year*12+$month);
                    if ($credit>$through) break;
                    if ($credit->toDateString()>$cut) $acquired+=$entitlement/12;
                }
            }
        }
        $requests=DB::table('cis_rh_records')->where('employee_id',$employee->id)->where('kind','ferias')
            ->where('review_status','aprovado')->where('details->end','>',$cut)->get(['id','reference_date','details']);
        if ($candidate) $requests->push($candidate);
        $calendarCache=[];
        $used=$reserved=$requested=0;
        foreach ($requests as $request) {
            $first=\Carbon\CarbonImmutable::parse(max($cut,$request->reference_date));
            if ($first->toDateString()===$cut) $first=$first->addDay();
            $last=json_decode($request->details,true,512,JSON_THROW_ON_ERROR)['end'];
            for ($day=$first;$day->toDateString()<=$last;$day=$day->addDay()) {
                $year=$day->year;
                if (!array_key_exists($year,$calendarCache)) {
                    $cal=DB::table('cis_rh_holiday_calendars')->where('year',$year);
                    $version=(clone $cal)->where('company',$employee->company)->latest('id')->first()
                        ?? $cal->where('company','')->latest('id')->first();
                    if (!$version) return ['status'=>'Configure o calendário de feriados de '.$year.'.'];
                    $calendarCache[$year]=array_column(json_decode($version->holidays,true,512,JSON_THROW_ON_ERROR),'date');
                }
                if (in_array($day->toDateString(),$calendarCache[$year],true)) continue;
                if ($candidate && (int)$request->id===(int)$candidate->id) $requested++;
                elseif ($day->toDateString()<=$today) $used++;
                else $reserved++;
            }
        }
        return ['opening'=>(int)$profile['leave_opening_days'],'acquired'=>$acquired,'used'=>$used,
            'reserved'=>$reserved,'requested'=>$requested,'available'=>(int)$profile['leave_opening_days']+$acquired-$used-$reserved];
    }

    public function employeeProfile(Request $r,int $id)
    {
        $this->gate($r);
        $this->profileAvailable();
        $row=DB::table('cis_rh_employees')->where('id',$id)->first();
        abort_unless($row,404,'Colaborador não encontrado.');
        $profile=$row->profile_encrypted?json_decode(Crypt::decryptString($row->profile_encrypted),true,512,JSON_THROW_ON_ERROR):[];
        unset($row->profile_encrypted);
        $row->branch_name=isset($row->branch_id)?DB::table('cis_branches')->where('id',$row->branch_id)->value('nome'):null;
        $contracts=DB::table('cis_rh_records')->where('employee_id',$id)->whereIn('kind',['contratos','adendas'])
            ->orderByDesc('reference_date')->orderByDesc('id')->get(['id','kind','parent_id','reference_date','review_status','details'])
            ->map(function ($contract) {
                $contract->details=json_decode($contract->details,true,512,JSON_THROW_ON_ERROR);
                return $contract;
            });
        return response()->json(['employee'=>$row,'profile'=>(object)$profile,'contracts'=>$contracts,'leave_balance'=>$this->leaveBalance($row,$profile)])->header('Cache-Control','no-store, private');
    }

    public function updateEmployee(Request $r,int $id)
    {
        $this->gate($r);
        $this->profileAvailable();
        $this->registrationAvailable();
        $d=$this->employeeData($r,true);
        DB::transaction(function () use ($r,$id,$d) {
            $row=DB::table('cis_rh_employees')->where('id',$id)->lockForUpdate()->first();
            abort_unless($row,404,'Colaborador não encontrado.');
            abort_if((int)$row->profile_revision!==(int)$d['revision'],409,'A ficha foi alterada entretanto. Volte a abri-la.');
            $old=$row->profile_encrypted?json_decode(Crypt::decryptString($row->profile_encrypted),true,512,JSON_THROW_ON_ERROR):[];
            $profile=array_replace($old,$d['profile']??[]);
            $base=array_diff_key($d,array_flip(['profile','revision']));
            if (isset($base['branch_id']) && (int)$base['branch_id']!==(int)$row->branch_id) {
                $this->registrationBranch((int)$base['branch_id']);
                $base['department_id']=$base['department_id']??null;
            }
            if (array_key_exists('department_id',$base)) {
                $department=$this->registrationDepartment($base['department_id'],(int)($base['branch_id']??$row->branch_id));
                $profile['department']=$department?->name;
            } elseif (array_key_exists('department',$old)) {
                $profile['department']=$old['department'];
            } else {
                unset($profile['department']);
            }
            $this->auditLeaveOpening($r,$id,$old,$profile);
            $revision=(int)$row->profile_revision+1;
            DB::table('cis_rh_employees')->where('id',$id)->update($base+[
                'profile_encrypted'=>Crypt::encryptString(json_encode($profile,JSON_THROW_ON_ERROR)),
                'profile_revision'=>$revision,'updated_at'=>now(),
            ]);
            $changed=array_keys(array_filter($profile,fn ($value,$key)=>($old[$key]??null)!==$value,ARRAY_FILTER_USE_BOTH));
            $this->audit($r,$id,null,'colaborador_editado',['anterior'=>array_intersect_key((array)$row,$base),
                'novo'=>$base,'campos_ficha'=>$changed,'revisao'=>$revision]);
        },3);
        return response()->json(['saved'=>true]);
    }

    public function record(Request $r,string $kind)
    {
        $this->gate($r);
        abort_unless(in_array($kind,self::KINDS,true),404);
        $parentKind=match ($kind) {'adendas'=>'contratos','prestacoes'=>'indemnizacoes',default=>null};
        $d=$r->validate([
            'employee_id'=>['required','integer','exists:cis_rh_employees,id'],
            'parent_id'=>[$parentKind?'required':'prohibited','nullable','integer'],
            'reference_date'=>['required','date_format:Y-m-d'],
            ...self::detailRules($kind),
        ]);
        $id=DB::transaction(function () use ($r,$kind,$parentKind,$d) {
            $employee=(int)$d['employee_id'];
            $parent=$d['parent_id']??null;
            if ($parentKind) {
                $existing=DB::table('cis_rh_records')->where('id',$parent)->where('kind',$parentKind)
                    ->where('employee_id',$employee)->lockForUpdate()->first();
                abort_unless($existing,422,'O registo associado deve pertencer ao mesmo colaborador.');
                abort_if($d['reference_date']<$existing->reference_date,422,'A data é anterior ao registo associado.');
            }
            if ($kind==='prestacoes') {
                abort_if(isset(json_decode($existing->details,true,512,JSON_THROW_ON_ERROR)['cancelled_at']),409,'O plano está anulado.');
                $previous=DB::table('cis_rh_records')->where('parent_id',$parent)->where('kind','prestacoes')->pluck('details')
                    ->sum(fn ($json)=>(int)round((float)json_decode($json,true,512,JSON_THROW_ON_ERROR)['amount']*100));
                $limit=(int)round((float)json_decode($existing->details,true,512,JSON_THROW_ON_ERROR)['amount']*100);
                abort_if($previous+(int)round((float)$d['amount']*100)>$limit,422,'O total das prestações excede a indemnização.');
            }
            $details=array_diff_key($d,array_flip(['employee_id','parent_id','reference_date']));
            $id=DB::table('cis_rh_records')->insertGetId(['employee_id'=>$employee,'parent_id'=>$parent,'kind'=>$kind,
                'reference_date'=>$d['reference_date'],'details'=>json_encode($details,JSON_THROW_ON_ERROR),
                'review_status'=>in_array($kind,self::REVIEWED,true)?'pendente':null,
                'created_at'=>now(),'updated_at'=>now()]);
            $this->audit($r,$employee,$id,$kind.'_criado',$d);
            return $id;
        });
        return response()->json(['id'=>$id],201);
    }

    private static function detailRules(string $kind): array
    {
        return match ($kind) {
            'contratos'=>['end'=>['nullable','date_format:Y-m-d','after_or_equal:reference_date'],
                'regime'=>['required','in:mensal,diario,hora'],'rate'=>self::MONEY],
            'adendas'=>['text'=>['required','string','max:2000'],'rate'=>self::MONEY],
            'ferias'=>['end'=>['required','date_format:Y-m-d','after_or_equal:reference_date'],'text'=>['nullable','string','max:500']],
            'indemnizacoes'=>['amount'=>self::MONEY,'text'=>['required','string','max:500']],
            'prestacoes'=>['amount'=>self::MONEY,'text'=>['nullable','string','max:500']],
        };
    }

    public function updateTerms(Request $r,int $id)
    {
        $this->gate($r);
        $kind=DB::table('cis_rh_records')->where('id',$id)->value('kind');
        abort_unless(in_array($kind,self::REVIEWED,true),404,'Registo de RH não encontrado.');
        $d=$r->validate(['revision'=>['required','integer','min:1'],
            'reference_date'=>['required','date_format:Y-m-d'],...self::detailRules($kind)]);
        DB::transaction(function () use ($r,$id,$d) {
            $row=DB::table('cis_rh_records')->where('id',$id)->lockForUpdate()->first();
            abort_unless($row,404);
            abort_if($row->review_status==='aprovado',409,'O registo aprovado fica bloqueado para edição.');
            abort_if((int)$row->revision!==(int)$d['revision'],409,'O registo mudou. Actualize a lista.');
            $details=array_diff_key($d,array_flip(['revision','reference_date']));
            if ($row->kind==='adendas') $this->checkAmendment($row,$d['reference_date'],false);
            $new=['reference_date'=>$d['reference_date'],'details'=>json_encode($details,JSON_THROW_ON_ERROR),
                'review_status'=>'pendente','revision'=>(int)$row->revision+1,'decided_by'=>null,'decided_at'=>null,
                'decision_note'=>null,'updated_at'=>now()];
            DB::table('cis_rh_records')->where('id',$id)->update($new);
            $this->audit($r,(int)$row->employee_id,$id,'termos_editados',['anterior'=>(array)$row,'novo'=>$new]);
        },3);
        return response()->json(['status'=>'pendente']);
    }

    public function decideTerms(Request $r,int $id)
    {
        $this->gate($r);
        Permissions::require($r->user(),'utilizadores');
        $d=$r->validate(['revision'=>['required','integer','min:1'],'decision'=>['required','in:aprovar,rejeitar'],
            'note'=>['required_if:decision,rejeitar','required_with:advance_days','nullable','string','max:255'],
            'advance_days'=>['sometimes','numeric','gt:0','max:30','decimal:0,2']]);
        DB::transaction(function () use ($r,$id,$d) {
            $person=DB::table('cis_rh_records')->where('id',$id)->value('employee_id');
            abort_unless($person,404,'Registo de RH não encontrado.');
            $employee=DB::table('cis_rh_employees')->where('id',$person)->lockForUpdate()->first();
            $row=DB::table('cis_rh_records')->where('id',$id)->lockForUpdate()->first();
            abort_unless($row&&in_array($row->kind,self::REVIEWED,true),404,'Registo de RH não encontrado.');
            abort_unless($row->review_status==='pendente'&&(int)$row->revision===(int)$d['revision'],409,'O registo já foi alterado ou decidido.');
            $approved=$d['decision']==='aprovar';
            $advanceDays=$d['advance_days']??null;
            abort_if($advanceDays!==null && (!$approved || $row->kind!=='ferias'),422,'A antecipação só se aplica à aprovação de férias.');
            $advance=null;
            if ($approved && $row->kind==='ferias') {
                $end=json_decode($row->details,true,512,JSON_THROW_ON_ERROR)['end'];
                $others=DB::table('cis_rh_records')->where('employee_id',$person)->where('kind','ferias')
                    ->where('review_status','aprovado')->where('reference_date','<=',$end)->pluck('details');
                abort_if($others->contains(fn ($json)=>json_decode($json,true,512,JSON_THROW_ON_ERROR)['end']>=$row->reference_date),
                    422,'O período sobrepõe-se a férias já aprovadas.');
                $profile=($employee->profile_encrypted??null)
                    ?json_decode(Crypt::decryptString($employee->profile_encrypted),true,512,JSON_THROW_ON_ERROR):[];
                if (isset($profile['leave_opening_date'])) {
                    $balance=$this->leaveBalance($employee,$profile,$row);
                    abort_if(isset($balance['status']),422,$balance['status']??'');
                    $missing=round(max(0,$balance['requested']-max(0,$balance['available'])),2);
                    if ($missing>0) {
                        $outstanding=round($balance['requested']-$balance['available'],2);
                        abort_if($outstanding>30,422,'A antecipação ultrapassa o limite de 30 dias.');
                        if ($advanceDays===null || (float)$advanceDays!==$missing) {
                            throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                                'message'=>'O pedido necessita de antecipar '.$missing.' dia(s).',
                                'advance_days'=>$missing,'available'=>$balance['available'],'requested'=>$balance['requested'],
                            ],409));
                        }
                        $advance=['dias'=>$missing,'saldo_antes'=>$balance['available'],
                            'saldo_depois'=>-$outstanding,'justificacao'=>$d['note']];
                    }
                }
                abort_if($advanceDays!==null && $advance===null,422,'Já não há dias a antecipar ou falta o saldo de abertura. Reveja o pedido.');
            }
            if ($approved && $row->kind==='adendas') {
                $this->checkAmendment($row,$row->reference_date,true);
                abort_if(DB::table('cis_rh_records')->where('parent_id',$row->parent_id)->where('kind','adendas')
                    ->where('reference_date',$row->reference_date)->where('review_status','aprovado')->exists(),
                    422,'Já existe uma adenda aprovada para este contrato e data.');
            }
            $new=['review_status'=>$approved?'aprovado':'rejeitado','revision'=>(int)$row->revision+1,
                'decided_by'=>$r->user()->id,'decided_at'=>now(),'decision_note'=>$d['note']??null,'updated_at'=>now()];
            DB::table('cis_rh_records')->where('id',$id)->update($new);
            $this->audit($r,(int)$person,$id,$approved?'termos_aprovados':'termos_rejeitados',
                ['anterior'=>(array)$row,'novo'=>$new,'antecipacao'=>$advance]);
        },3);
        return response()->json(['saved'=>true]);
    }

    private function checkAmendment(object $row,string $date,bool $approving): void
    {
        $parent=DB::table('cis_rh_records')->where('id',$row->parent_id)->where('kind','contratos')
            ->where('employee_id',$row->employee_id)->lockForUpdate()->first();
        abort_unless($parent,422,'Contrato associado indisponível.');
        $end=json_decode($parent->details,true,512,JSON_THROW_ON_ERROR)['end']??null;
        abort_if($date<$parent->reference_date||($end&&$date>$end),422,'A data da adenda tem de estar dentro da vigência do contrato.');
        abort_if($approving&&$parent->review_status!=='aprovado',422,'Aprove primeiro o contrato associado.');
    }

    private function indemnityPlan(Request $r): array
    {
        $d=$r->validate([
            'employee_id'=>['required','integer','exists:cis_rh_employees,id'],
            'reference_date'=>['required','date_format:Y-m-d'],
            'salary_base'=>self::MONEY,
            'months'=>['required','integer','between:1,120'],
            'due_day'=>['required','integer','between:1,31'],
            'first_month'=>['required','date_format:Y-m'],
            'text'=>['required','string','max:500'],
        ]);
        $employee=DB::table('cis_rh_employees')->where('id',$d['employee_id'])->first();
        abort_unless($employee,422,'Colaborador indisponível.');
        $start=\Carbon\CarbonImmutable::parse($employee->admission);
        $reference=\Carbon\CarbonImmutable::parse($d['reference_date']);
        abort_if($reference->lessThan($start),422,'A referência não pode anteceder a admissão.');
        $years=$reference->year-$start->year-((int)$reference->format('md')<(int)$start->format('md')?1:0);
        $base=(int)round((float)$d['salary_base']*100);
        $total=$base*$years;
        abort_if($total<(int)$d['months']||$total>999999999900,422,'O total deve permitir prestações positivas e caber no limite monetário.');
        $monthly=intdiv($total,(int)$d['months']);
        $first=\Carbon\CarbonImmutable::parse($d['first_month'].'-01');
        $plan=[];
        for ($i=0;$i<(int)$d['months'];$i++) {
            $month=$first->addMonthsNoOverflow($i);
            $date=$month->day(min((int)$d['due_day'],$month->daysInMonth))->toDateString();
            abort_if($date<$d['reference_date'],422,'A prestação não pode vencer antes da data de referência.');
            $plan[]=['date'=>$date,'cents'=>$i+1===(int)$d['months']?$total-$monthly*$i:$monthly];
        }
        $output=['input'=>$d,'years'=>$years,'base_cents'=>$base,'total_cents'=>$total,'installments'=>$plan,
            'admission'=>$employee->admission];
        return $output+['signature'=>hash_hmac('sha256',json_encode($output,JSON_THROW_ON_ERROR),(string)config('app.key'))];
    }

    public function quoteIndemnity(Request $r)
    {
        $this->gate($r);
        return response()->json($this->indemnityPlan($r))->header('Cache-Control','no-store, private');
    }

    public function createIndemnityPlan(Request $r)
    {
        $this->gate($r);
        $sig=$r->validate(['signature'=>['required','string','size:64'],'confirm'=>['required','accepted']])['signature'];
        $id=DB::transaction(function () use ($r,$sig) {
            $plan=$this->indemnityPlan($r);
            abort_unless(hash_equals($plan['signature'],$sig),409,'Reveja a prévia. As condições mudaram.');
            $input=$plan['input'];
            $employee=(int)$input['employee_id'];
            DB::table('cis_rh_employees')->where('id',$employee)->lockForUpdate()->first();
            abort_if(DB::table('cis_rh_records')->where('employee_id',$employee)->where('kind','indemnizacoes')
                ->where('reference_date',$input['reference_date'])->where('details->plan_signature',$sig)->exists(),
                409,'Este plano já foi guardado.');
            $amount=fn (int $cents)=>number_format($cents/100,2,'.','');
            $parent=['amount'=>$amount($plan['total_cents']),'salary_base'=>$amount($plan['base_cents']),
                'years'=>$plan['years'],'text'=>$input['text'],'plan_signature'=>$sig];
            $meta=['employee_id'=>$employee,'created_at'=>now(),'updated_at'=>now()];
            $id=DB::table('cis_rh_records')->insertGetId($meta+['kind'=>'indemnizacoes','reference_date'=>$input['reference_date'],
                'details'=>json_encode($parent,JSON_THROW_ON_ERROR)]);
            foreach ($plan['installments'] as $index=>$row) {
                $child=['amount'=>$amount($row['cents']),'text'=>'Prestação '.($index+1)];
                DB::table('cis_rh_records')->insert($meta+['kind'=>'prestacoes','parent_id'=>$id,
                    'reference_date'=>$row['date'],'details'=>json_encode($child,JSON_THROW_ON_ERROR)]);
            }
            $this->audit($r,$employee,$id,'plano_indemnizacao',$plan);
            return $id;
        },3);
        return response()->json(['id'=>$id],201);
    }

    public function indemnityPlanDetails(Request $r,int $id)
    {
        $this->gate($r);
        $plan=DB::table('cis_rh_records as p')->join('cis_rh_employees as e','e.id','=','p.employee_id')
            ->where('p.kind','indemnizacoes')->where('p.id',$id)->first(['p.*','e.name','e.code']);
        abort_unless($plan,404,'Plano de indemnização não encontrado.');
        $details=json_decode($plan->details,true,512,JSON_THROW_ON_ERROR);
        $parts=DB::table('cis_rh_records')->where('kind','prestacoes')->where('parent_id',$id)
            ->orderBy('reference_date')->orderBy('id')->get(['id','reference_date','details'])->map(function ($part) {
                $data=json_decode($part->details,true,512,JSON_THROW_ON_ERROR);
                return ['id'=>$part->id,'due'=>$part->reference_date,'amount'=>$data['amount'],
                    'paid_on'=>$data['paid_on']??null,'reference'=>$data['payment_reference']??null];
            });
        return response()->json(['id'=>$id,'name'=>$plan->name,'code'=>$plan->code,'revision'=>(int)$plan->revision,
            'date'=>$plan->reference_date,'description'=>$details['text']??null,'total'=>$details['amount'],
            'cancelled_at'=>$details['cancelled_at']??null,'reason'=>$details['cancellation_reason']??null,
            'can_cancel'=>Permissions::can($r->user(),'utilizadores')&&!isset($details['cancelled_at'])&&!$parts->contains(fn ($p)=>$p['paid_on']!==null),
            'installments'=>$parts])->header('Cache-Control','no-store, private');
    }

    public function cancelIndemnityPlan(Request $r,int $id)
    {
        $this->gate($r);
        Permissions::require($r->user(),'utilizadores');
        $d=$r->validate(['revision'=>['required','integer','min:1'],'reason'=>['required','string','max:255']]);
        DB::transaction(function () use ($r,$id,$d) {
            $plan=DB::table('cis_rh_records')->where('id',$id)->where('kind','indemnizacoes')->lockForUpdate()->first();
            abort_unless($plan,404,'Plano de indemnização não encontrado.');
            $before=json_decode($plan->details,true,512,JSON_THROW_ON_ERROR);
            abort_if(isset($before['cancelled_at']) || (int)$plan->revision!==(int)$d['revision'],409,'O plano já foi alterado.');
            abort_if(DB::table('cis_rh_records')->where('kind','prestacoes')->where('parent_id',$id)
                ->whereNotNull('details->paid_on')->exists(),409,'Um plano com pagamentos não pode ser anulado.');
            $after=$before+['cancelled_at'=>now('Africa/Maputo')->toDateTimeString(),'cancellation_reason'=>trim($d['reason'])];
            DB::table('cis_rh_records')->where('id',$id)->update(['details'=>json_encode($after,JSON_THROW_ON_ERROR),
                'revision'=>(int)$plan->revision+1,'updated_at'=>now()]);
            $this->audit($r,(int)$plan->employee_id,$id,'plano_indemnizacao_anulado',['anterior'=>$before,'novo'=>$after]);
        },3);
        return response()->json(['saved'=>true]);
    }

    public function payIndemnityInstallment(Request $r,int $id)
    {
        $this->gate($r);
        $data=$r->validate(['revision'=>['required','integer','min:1'],'paid_on'=>['required','date_format:Y-m-d'],
            'reference'=>['required','string','min:4','max:120'],'confirm'=>['required','accepted']]);
        abort_if($data['paid_on']>now('Africa/Maputo')->toDateString(),422,'A data de pagamento não pode ser futura.');
        DB::transaction(function () use ($r,$id,$data) {
            $parentId=DB::table('cis_rh_records')->where('id',$id)->where('kind','prestacoes')->value('parent_id');
            $parent=DB::table('cis_rh_records')->where('id',$parentId)->where('kind','indemnizacoes')->lockForUpdate()->first();
            abort_unless($parent,404,'Plano de indemnização não encontrado.');
            abort_if(isset(json_decode($parent->details,true,512,JSON_THROW_ON_ERROR)['cancelled_at']),409,'O plano está anulado.');
            $row=DB::table('cis_rh_records')->where('id',$id)->where('kind','prestacoes')->lockForUpdate()->first();
            abort_unless($row,404,'Prestação de indemnização não encontrada.');
            $details=json_decode($row->details,true,512,JSON_THROW_ON_ERROR);
            abort_if(isset($details['paid_on'])||(int)$row->revision!==(int)$data['revision'],
                409,'A prestação já foi paga ou alterada. Actualize a lista.');
            abort_if((float)$details['amount']<=0,422,'A prestação não tem um montante positivo a liquidar.');
            abort_unless($parent&&$data['paid_on']>=$parent->reference_date,422,'Confirme a data da indemnização antes de registar o pagamento.');
            $paid=$details+['paid_on'=>$data['paid_on'],'payment_reference'=>trim($data['reference'])];
            DB::table('cis_rh_records')->where('id',$id)->update(['details'=>json_encode($paid,JSON_THROW_ON_ERROR),
                'revision'=>(int)$row->revision+1,'updated_at'=>now()]);
            $this->audit($r,(int)$row->employee_id,$id,'prestacao_paga',['anterior'=>$details,'novo'=>$paid]);
        },3);
        return response()->json(['saved'=>true]);
    }

    private function canLink(Request $r): void
    {
        $this->gate($r);
        Permissions::require($r->user(),'utilizadores');
        abort_unless(Schema::hasTable('cis_rh_user_links'),503,'Esta funcionalidade ainda não está activada. Contacte o suporte técnico.');
    }

    public function userOptions(Request $r,int $employee)
    {
        $this->canLink($r);
        abort_unless(DB::table('cis_rh_employees')->where('id',$employee)->exists(),404,'Colaborador não encontrado.');
        $d=$r->validate(['q'=>['nullable','string','max:160']]);
        $q=trim($d['q']??'');
        $list=DB::table('users as u')->leftJoin('cis_rh_user_links as l','l.user_id','=','u.id')
            ->where('u.active',true)->whereNull('l.employee_id')
            ->when($q!=='',fn ($query)=>$query->where(fn ($match)=>$match->where('u.name','like','%'.$q.'%')
                ->orWhere('u.email','like','%'.$q.'%')))
            ->orderBy('u.name')->orderBy('u.id')->limit(25)->get(['u.id','u.name','u.email']);
        return response()->json(['users'=>$list])->header('Cache-Control','no-store, private');
    }

    public function linkUser(Request $r,int $employee)
    {
        $this->canLink($r);
        $d=$r->validate(['user_id'=>['present','nullable','integer','min:1'],
            'previous_user_id'=>['present','nullable','integer','min:1']]);
        $next=$d['user_id']===null?null:(int)$d['user_id'];
        $expected=$d['previous_user_id']===null?null:(int)$d['previous_user_id'];
        try {
            DB::transaction(function () use ($r,$employee,$next,$expected) {
                $person=DB::table('cis_rh_employees')->where('id',$employee)->lockForUpdate()->first();
                abort_unless($person,404,'Colaborador não encontrado.');
                $current=DB::table('cis_rh_user_links')->where('employee_id',$employee)->value('user_id');
                $previous=$current===null?null:(int)$current;
                abort_if($previous!==$expected,409,'A associação mudou. Actualize a lista de colaboradores.');
                if ($previous===$next) return;
                if ($next===null) {
                    DB::table('cis_rh_user_links')->where('employee_id',$employee)->delete();
                } else {
                    abort_unless($person->status==='activo',422,'Só pode associar uma conta a um colaborador activo.');
                    $account=DB::table('users')->where('id',$next)->lockForUpdate()->first(['id','active']);
                    abort_unless($account && $account->active,422,'Seleccione uma conta activa do CIS.');
                    abort_if(DB::table('cis_rh_user_links')->where('user_id',$next)->exists(),409,
                        'Esta conta já está associada a outro colaborador.');
                    if ($previous===null) {
                        DB::table('cis_rh_user_links')->insert(['employee_id'=>$employee,'user_id'=>$next,'created_at'=>now(),'updated_at'=>now()]);
                    } else {
                        DB::table('cis_rh_user_links')->where('employee_id',$employee)->update(['user_id'=>$next,'updated_at'=>now()]);
                    }
                }
                $this->audit($r,$employee,null,'utilizador_associado',['anterior'=>$previous,'novo'=>$next]);
            },3);
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            abort(409,'Esta conta já está associada a outro colaborador.');
        }
        return response()->json(['user_id'=>$next]);
    }

    private function audit(Request $r,int $employee,?int $record,string $action,array $snapshot): void
    {
        DB::table('cis_rh_record_audit')->insert(['employee_id'=>$employee,'record_id'=>$record,
            'user_id'=>$r->user()->id,'source'=>'cis','action'=>$action,'snapshot'=>json_encode($snapshot,JSON_THROW_ON_ERROR),
            'created_at'=>now()]);
    }
}
