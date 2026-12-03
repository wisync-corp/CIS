<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\Permissions;
use App\Support\RhPayrollCalculation;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class RhPayrollController extends Controller
{
    private function gate(Request $r): void
    {
        Permissions::require($r->user(),'definicoes');
        abort_unless(Schema::hasTable('cis_rh_payroll_events') && Schema::hasTable('cis_rh_payroll_periods'),503,'Esta funcionalidade ainda não está activada. Contacte o suporte técnico.');
    }

    public function index(Request $r)
    {
        $this->gate($r);
        $d=$r->validate(['period'=>['required','date_format:Y-m']]);
        $rows=DB::table('cis_rh_payroll as p')->join('cis_rh_employees as e','e.id','=','p.employee_id')
            ->where('p.period',$d['period'].'-01')->orderBy('e.name')->orderBy('p.id')
            ->paginate(30,['p.*','e.name','e.company','e.code'])->through(function ($row) {
                $row->input=json_decode($row->input,true,512,JSON_THROW_ON_ERROR);
                $row->calculation=json_decode($row->calculation,true,512,JSON_THROW_ON_ERROR);
                return $row;
            });
        $period=DB::table('cis_rh_payroll_periods')->where('period',$d['period'].'-01')->first();
        return response()->json($rows->toArray()+['period_status'=>!$period?'por_abrir':($period->closed_at?'fechado':'aberto')])->header('Cache-Control','no-store, private');
    }

    public function candidates(Request $r)
    {
        $this->gate($r);
        $d=$r->validate(['period'=>['required','date_format:Y-m']]);
        [$period,$start,$end]=self::periodDates($d['period']);
        $employees=DB::table('cis_rh_employees as e')->where('e.admission','<=',$end)
            ->whereNotExists(fn ($q)=>$q->selectRaw('1')->from('cis_rh_payroll as p')
                ->whereColumn('p.employee_id','e.id')->where('p.period',$period))
            ->orderBy('e.name')->orderBy('e.id')->paginate(30,['e.id','e.name','e.code','e.company','e.status']);
        $contracts=DB::table('cis_rh_records')->where('kind','contratos')->where('review_status','aprovado')
            ->whereIn('employee_id',$employees->pluck('id'))->where('reference_date','<=',$end)
            ->get(['employee_id','details'])->filter(fn ($row)=>self::contractOverlaps($row,$start))->groupBy('employee_id');
        $employees->through(function ($employee) use ($contracts) {
            $count=$contracts->get($employee->id,collect())->count();
            $employee->eligible=$employee->status==='activo'&&$count===1;
            $employee->reason=match (true) {
                $employee->status!=='activo'=>'Cadastro inactivo.',
                $count===0=>'Sem contrato aprovado aplicável ao período.',
                $count>1=>'Mais de um contrato aplicável ao período.',
                default=>null,
            };
            return $employee;
        });
        return response()->json($employees)->header('Cache-Control','no-store, private');
    }

    private static function periodDates(string $month): array
    {
        $cut=CarbonImmutable::createFromFormat('!Y-m-d',$month.'-20');
        return [$month.'-01',$cut->subMonthNoOverflow()->addDay()->toDateString(),$cut->toDateString()];
    }

    private static function contractOverlaps(object $row,string $start): bool
    {
        $end=json_decode($row->details,true,512,JSON_THROW_ON_ERROR)['end']??null;
        return !$end || $end>=$start;
    }

    private function inputs(Request $r): array
    {
        $money=['required','numeric','min:0','max:9999999999','decimal:0,2'];
        return $r->validate([
            'employee_id'=>['required','integer','exists:cis_rh_employees,id'],
            'period'=>['required','date_format:Y-m'],
            'days_worked'=>['required','numeric','min:0','max:31','decimal:0,2'],
            'hours_worked'=>['required','numeric','min:0','max:744','decimal:0,2'],
            'unjustified_absences'=>['required','numeric','min:0','max:31','decimal:0,2'],
            'overtime'=>$money,'allowances'=>$money,'bonus'=>$money,'other_earnings'=>$money,'other_deductions'=>$money,
            'contribute'=>['required','boolean'],'dependents'=>['required','integer','min:0','max:100'],
            'department'=>['required','string','max:80'],
        ]);
    }

    private function applicableContract(object $employee,string $start,string $reference): object
    {
        abort_if($employee->admission>$reference,422,'A admissão é posterior ao período da folha.');
        $contracts=DB::table('cis_rh_records')->where('employee_id',$employee->id)->where('kind','contratos')->where('review_status','aprovado')
            ->where('reference_date','<=',$reference)->orderByDesc('reference_date')->get()
            ->filter(fn ($row)=>self::contractOverlaps($row,$start))->values();
        abort_unless($contracts->count()===1,422,'O período exige um único contrato aplicável. Confira os contratos do colaborador.');
        return $contracts->first();
    }

    private function calculate(array $input): array
    {
        $employee=DB::table('cis_rh_employees')->where('id',$input['employee_id'])->first();
        abort_unless($employee,404,'Colaborador não encontrado.');
        [,$start,$reference]=self::periodDates($input['period']);
        $contract=$this->applicableContract($employee,$start,$reference);
        $details=json_decode($contract->details,true,512,JSON_THROW_ON_ERROR);
        $amendments=DB::table('cis_rh_records')->where('parent_id',$contract->id)->where('kind','adendas')->where('review_status','aprovado')
            ->where('reference_date','<=',$reference)->orderByDesc('reference_date')->orderByDesc('id')->limit(2)->get();
        abort_if($amendments->count()===2 && $amendments[0]->reference_date===$amendments[1]->reference_date,
            422,'Há duas adendas para a mesma data. Confirme qual se aplica.');
        $amendment=$amendments->first();
        $rate=$amendment?json_decode($amendment->details,true,512,JSON_THROW_ON_ERROR)['rate']:$details['rate'];
        $input+=['regime'=>$details['regime'],'rate'=>$rate,'contract_id'=>$contract->id,'amendment_id'=>$amendment?->id];
        $rules=RhSettingsController::rulesFor($reference,$employee->company,$employee->category,$employee->code);
        $calendarCache=[];
        [$leaveDays,$leaveIds]=$this->paidLeave($employee,$contract,$details,$start,$reference,$calendarCache);
        if ($leaveIds) {
            $rules['paid_leave']=['days'=>$leaveDays,'requests'=>$leaveIds];
        }
        $result=RhPayrollCalculation::run($input,$rules);
        $payload=['input'=>$input]+$result;
        return $payload+['signature'=>hash_hmac('sha256',json_encode($payload,JSON_THROW_ON_ERROR),(string)config('app.key'))];
    }

    public function simulate(Request $r)
    {
        $this->gate($r);
        $money=['required','numeric','min:0','max:9999999999','decimal:0,2'];
        $data=$r->validate([
            'direction'=>['required','in:gross,net'],
            'reference'=>['required','date_format:Y-m-d'],
            'amount'=>['nullable','numeric','min:0','max:9999999999','decimal:0,2'],'allowances'=>$money,'bonus'=>$money,'overtime'=>$money,
            'other_earnings'=>$money,'other_deductions'=>$money,
            'contribute'=>['required','boolean'],'dependents'=>['required','integer','min:0','max:100'],
            'regime'=>['sometimes','in:mensal,hora,diario'],
            'branch_id'=>['required_with:employee_code','nullable','integer','min:1'],
            'category'=>['nullable','string','max:80'],
            'employee_code'=>['nullable','string','max:32'],
            'days_worked'=>['nullable','numeric','min:0','max:31','decimal:0,2'],
            'hours_worked'=>['nullable','numeric','min:0','max:744','decimal:0,2'],
            'unjustified_absences'=>['nullable','numeric','min:0','max:31','decimal:0,2'],
            'department'=>['nullable','string','max:80'],
        ]);
        $company='';
        $category=$data['category']??'';
        $code=$data['employee_code']??'';
        if (isset($data['branch_id'])) {
            $branch=DB::table('cis_branches')->where('id',$data['branch_id'])->where('activo',true)->first();
            abort_unless($branch,422,'Seleccione um balcão activo.');
            $company=$branch->codigo;
            if ($code!=='') {
                $employee=DB::table('cis_rh_employees')->where('branch_id',$branch->id)->where('code',$code)->first();
                abort_unless($employee,422,'O código de colaborador indicado não pertence ao balcão.');
                $company=$employee->company;
                $category=$employee->category;
            }
        }
        $rules=RhSettingsController::rulesFor($data['reference'],$company,$category,$code);
        // Simulação: parâmetros em falta usam valores por omissão (sinalizados no resultado);
        // sem tabela de IRPS a simulação continua e avisa que o IRPS não foi calculado.
        $defaults=['BASE_DIAS_MES'=>'30','BASE_HORAS_DIA'=>'8','INSS_CONDICAO_CANALIZAR'=>'Sim','INSS_TAXA_COLAB'=>'0.03','INSS_TAXA_EMP'=>'0.04',
            'INSS_COLAB_ARRED_CASAS'=>'2','INSS_EMP_ARRED_CASAS'=>'2','IRPS_ARRED_CASAS'=>'2','ARRED_CASAS_DEFAULT'=>'2','IRPS_DEPENDENTES_MAX'=>'4',
            'DIAS_TRABALHADOS_MODO'=>'base_mensal'];
        $present=collect($rules['parametros'])->pluck('Codigo_Parametro')->all();
        $assumed=[];
        foreach ($defaults as $key=>$value) {
            if (in_array($key,$present,true)) continue;
            $assumed[$key]=$value;
            $rules['parametros'][]=['Codigo_Parametro'=>$key,'Valor'=>$value,'Tipo_Valor'=>'Decimal','Nivel_Aplicacao'=>'global','Empresa'=>'','Categoria'=>'',
                'Codigo_Colaborador'=>'','Vigencia_Inicio'=>$data['reference'],'Vigencia_Fim'=>null,'Versao'=>0,'Estado'=>'Por omissão'];
        }
        $rules['sem_tabela_irps_permitido']=true;
        $input=$data;
        $input['department']=$data['department']??'';
        $input['regime']=$data['direction']==='net'?'mensal':($data['regime']??'mensal');
        if ($data['direction']==='net') unset($input['days_worked']);
        $input['unjustified_absences']=$data['direction']==='net'?0:($data['unjustified_absences']??0);
        $input['rate']=$data['amount']??null;
        $parameters=collect($rules['parametros']);
        $ranks=['global'=>0,'empresa'=>1,'categoria'=>2,'colaborador'=>3];
        $configured=fn ($key)=>$parameters->where('Codigo_Parametro',$key)
            ->sortByDesc(fn ($p)=>$ranks[$p['Nivel_Aplicacao']])->first()['Valor']??null;
        if ($input['regime']==='hora') {
            abort_unless(isset($data['hours_worked']),422,'Indique as horas trabalhadas.');
            $input['rate']??=$configured('VALOR_HORA');
        }
        if ($input['regime']==='diario') {
            abort_unless(isset($data['days_worked']),422,'Indique os dias trabalhados.');
            $input['rate']??=$configured('VALOR_DIA');
        }
        if ($data['direction']==='gross'&&$input['regime']==='mensal'&&!isset($input['days_worked'])) {
            $mode=$configured('DIAS_TRABALHADOS_MODO');
            abort_if($mode==='confirmar',422,'As Definições de RH exigem a indicação dos dias trabalhados.');
            if ($mode==='dias_uteis') {
                $date=CarbonImmutable::parse($data['reference']);
                $month=$date->day>20?$date->addMonthNoOverflow():$date;
                [,$start,$end]=self::periodDates($month->format('Y-m'));
                $cache=[];
                [$input['days_worked']]=$this->businessDays($start,$end,$company,$cache);
            }
        }
        abort_if($input['rate']===null,422,'Indique o montante para o cálculo ou configure o valor por hora nas Definições de RH.');
        $result=$data['direction']==='gross'
            ? RhPayrollCalculation::run($input,$rules)
            : RhPayrollCalculation::grossForNet($input,$rules);
        $result['assumidos']=$assumed;
        $result['sem_tabela_irps']=empty($rules['escaloes']);
        $result['dias_trabalhados']=$input['days_worked']??null;
        return response()->json($result)->header('Cache-Control','no-store, private');
    }

    public function preview(Request $r)
    {
        $this->gate($r);
        return response()->json($this->calculate($this->inputs($r)))->header('Cache-Control','no-store, private');
    }

    public function save(Request $r)
    {
        $this->gate($r);
        $input=$this->inputs($r);
        $checks=$r->validate(['version'=>['nullable','integer','min:1'],'signature'=>['required','string','size:64']]);
        $expected=$checks['version']??null;
        try {
            $id=DB::transaction(function () use ($input,$r,$expected,$checks) {
                $this->lockPeriod($input['period'].'-01');
                $existing=DB::table('cis_rh_payroll')->where('employee_id',$input['employee_id'])
                    ->where('period',$input['period'].'-01')->lockForUpdate()->first();
                abort_if($existing && ($existing->status==='finalizado'||$expected===null||(int)$existing->version!==(int)$expected),
                    409,'O lançamento foi alterado ou finalizado. Actualize a lista.');
                abort_if(!$existing&&$expected!==null,409,'O lançamento já não está disponível.');
                $result=$this->calculate($input);
                abort_unless(hash_equals($result['signature'],$checks['signature']),409,'O cálculo mudou. Reveja uma nova prévia.');
                $version=($existing?(int)$existing->version:0)+1;
                $wasCalculated=$existing && is_array(json_decode($existing->calculation,true,512,JSON_THROW_ON_ERROR)['amounts']??null);
                $row=['input'=>json_encode($result['input'],JSON_THROW_ON_ERROR),
                    'calculation'=>json_encode($result,JSON_THROW_ON_ERROR),'status'=>$wasCalculated?'alterado':'pendente',
                    'version'=>$version,'updated_at'=>now()];
                if ($existing) {
                    $id=(int)$existing->id;
                    DB::table('cis_rh_payroll')->where('id',$id)->update($row);
                } else {
                    $id=DB::table('cis_rh_payroll')->insertGetId($row+['employee_id'=>$input['employee_id'],
                        'period'=>$input['period'].'-01','created_at'=>now()]);
                }
                $this->event($id,$r,$row['status'],$version,$row['calculation']);
                return $id;
            });
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            abort(409,'O lançamento já existe. Actualize a lista.');
        }
        return response()->json(['id'=>$id],201);
    }

    public function finalize(Request $r,int $id)
    {
        $this->gate($r);
        $d=$r->validate(['version'=>['required','integer','min:1'],'confirm'=>['required','accepted']]);
        DB::transaction(function () use ($r,$d,$id) {
            $period=DB::table('cis_rh_payroll')->where('id',$id)->value('period');
            abort_unless($period,404,'Lançamento não encontrado.');
            $this->lockPeriod($period);
            $row=DB::table('cis_rh_payroll')->where('id',$id)->lockForUpdate()->first();
            abort_unless($row,404,'Lançamento não encontrado.');
            abort_if($row->status==='finalizado'||(int)$row->version!==(int)$d['version'],409,'O estado do lançamento mudou.');
            abort_unless(is_array(json_decode($row->calculation,true,512,JSON_THROW_ON_ERROR)['amounts']??null),
                422,'Confirme os dados e calcule o lançamento antes de finalizar.');
            $version=(int)$row->version+1;
            DB::table('cis_rh_payroll')->where('id',$id)->update(['status'=>'finalizado','version'=>$version,'updated_at'=>now()]);
            $this->event($id,$r,'finalizado',$version,$row->calculation);
        });
        return response()->json(['id'=>$id,'status'=>'finalizado']);
    }

    public function generate(Request $r)
    {
        $this->gate($r);
        $d=$r->validate(['period'=>['required','date_format:Y-m'],'after'=>['nullable','integer','min:0']]);
        [$period,$start,$reference]=self::periodDates($d['period']);
        $workers=DB::table('cis_rh_employees as e')->where('e.status','activo')->where('e.admission','<=',$reference)
            ->where('e.id','>',$d['after']??0)->whereNotExists(fn ($q)=>$q->selectRaw('1')->from('cis_rh_payroll as p')
                ->whereColumn('p.employee_id','e.id')->where('p.period',$period))
            ->orderBy('e.id')->limit(26)->get();
        $issues=[];
        $created=0;
        $calendars=[];
        $batch=$workers->take(25);
        foreach ($batch as $worker) {
            try {
                $created+=DB::transaction(function () use ($r,$d,$period,$start,$reference,$worker,&$calendars) {
                    $this->lockPeriod($period);
                    if (DB::table('cis_rh_payroll')->where('employee_id',$worker->id)->where('period',$period)->exists()) return 0;
                    $employee=DB::table('cis_rh_employees')->where('id',$worker->id)->first();
                    if (!$employee||$employee->status!=='activo') return 0;
                    $contract=$this->applicableContract($employee,$start,$reference);
                    $details=json_decode($contract->details,true,512,JSON_THROW_ON_ERROR);
                    $rules=RhSettingsController::rulesFor($reference,$employee->company,$employee->category,$employee->code);
                    $effective=collect($rules['parametros'])->sortByDesc(fn ($row)=>array_search(
                        strtolower($row['Nivel_Aplicacao']),['global','empresa','categoria','colaborador'],true));
                    $value=fn ($key)=>$effective->firstWhere('Codigo_Parametro',$key);
                    $mode=$value('DIAS_TRABALHADOS_MODO');
                    $base=$value('BASE_DIAS_MES');
                    $days=null;
                    $calendarVersions=[];
                    if ($details['regime']==='mensal') {
                        abort_unless(isset($mode['Valor']),422,'Configure o preenchimento dos dias trabalhados em Definições de RH.');
                        if ($mode['Valor']==='base_mensal'&&$employee->admission<=$start&&$contract->reference_date<=$start
                            && (empty($details['end'])||$details['end']>=$reference)) {
                            abort_unless(isset($base['Valor']),422,'Configure os dias base do mês em Definições de RH.');
                            $days=$base['Valor'];
                        } elseif ($mode['Valor']==='dias_uteis') {
                            $from=max($start,$employee->admission,$contract->reference_date);
                            $to=min($reference,$details['end']??$reference);
                            [$days,$calendarVersions]=$this->businessDays($from,$to,$employee->company,$calendars);
                        }
                    }
                    if ($days!==null) {
                        [$leaveDays]=$this->paidLeave($employee,$contract,$details,$start,$reference,$calendars);
                        if ($leaveDays>0) $days=max(0,(float)$days-$leaveDays);
                    }
                    $input=['employee_id'=>(int)$employee->id,'period'=>$d['period'],'days_worked'=>$days,'hours_worked'=>null];
                    $snapshot=json_encode(['input'=>$input,'amounts'=>null,'rules'=>['reference'=>$reference,
                        'contract_id'=>$contract->id,'days_mode'=>$mode,'base_days'=>$days!==null&&($mode['Valor']??null)==='base_mensal'?$base:null,'holiday_calendars'=>$calendarVersions]],JSON_THROW_ON_ERROR);
                    $id=DB::table('cis_rh_payroll')->insertGetId(['employee_id'=>$employee->id,'period'=>$period,'status'=>'pendente',
                        'input'=>json_encode($input,JSON_THROW_ON_ERROR),'calculation'=>$snapshot,'version'=>1,'created_at'=>now(),'updated_at'=>now()]);
                    $this->event($id,$r,'pendente',1,$snapshot);
                    return 1;
                },3);
            } catch (HttpExceptionInterface $e) {
                if ($e->getStatusCode()!==422) throw $e;
                $issues[]=['id'=>$worker->id,'message'=>$e->getMessage()];
            }
        }
        if ($batch->isEmpty()) DB::transaction(fn ()=>$this->lockPeriod($period));
        return response()->json(['created'=>$created,'issues'=>$issues,'next'=>$workers->count()>25?$batch->last()->id:null]);
    }

    private function paidLeave(object $employee,object $contract,array $details,string $start,string $end,array &$cache): array
    {
        $start=max($start,$employee->admission,$contract->reference_date);
        $end=min($end,$details['end']??$end);
        if ($start>$end) return [0,[]];
        $requests=DB::table('cis_rh_records')->where('employee_id',$employee->id)->where('kind','ferias')
            ->where('review_status','aprovado')->where('reference_date','<=',$end)->where('details->end','>=',$start)
            ->orderBy('reference_date')->orderBy('id')->get(['id','reference_date','details']);
        $days=0;
        $ids=[];
        $coveredThrough=null;
        foreach ($requests as $request) {
            $from=max($start,$request->reference_date);
            $to=min($end,json_decode($request->details,true,512,JSON_THROW_ON_ERROR)['end']);
            if ($coveredThrough!==null && $from<=$coveredThrough) {
                $from=CarbonImmutable::parse($coveredThrough)->addDay()->toDateString();
            }
            if ($from>$to) continue;
            [$count]=$this->businessDays($from,$to,$employee->company,$cache);
            $days+=$count;
            $coveredThrough=$to;
            $ids[]=(int)$request->id;
        }
        return [$days,$ids];
    }

    private function businessDays(string $from,string $to,string $company,array &$cache): array
    {
        if ($from>$to) return [0,[]];
        abort_unless(Schema::hasTable('cis_rh_holiday_calendars'),503,'Esta funcionalidade ainda não está activada. Contacte o suporte técnico.');
        $start=CarbonImmutable::createFromFormat('!Y-m-d',$from);
        $end=CarbonImmutable::createFromFormat('!Y-m-d',$to);
        $holidays=[];
        $versions=[];
        for ($year=$start->year;$year<=$end->year;$year++) {
            $key=$year.'|'.$company;
            if (!array_key_exists($key,$cache)) {
                $query=DB::table('cis_rh_holiday_calendars')->where('year',$year);
                $override=$company!==''?(clone $query)->where('company',$company)->latest('id')->first():null;
                $cache[$key]=$override??$query->where('company','')->latest('id')->first();
            }
            $calendar=$cache[$key];
            abort_unless($calendar,422,'Configure um calendário de feriados para '.$year.' nas Definições de RH.');
            foreach (json_decode($calendar->holidays,true,512,JSON_THROW_ON_ERROR) as $holiday) $holidays[$holiday['date']]=true;
            $versions[]=['id'=>(int)$calendar->id,'year'=>$year,'company'=>$calendar->company];
        }
        $days=0;
        for ($day=$start;$day<=$end;$day=$day->addDay()) {
            if (!$day->isWeekend()&&!isset($holidays[$day->toDateString()])) $days++;
        }
        return [$days,$versions];
    }

    public function openPeriod(Request $r)
    {
        $this->gate($r);
        $data=$r->validate(['period'=>['required','date_format:Y-m']]);
        $period=$data['period'].'-01';
        DB::transaction(function () use ($r,$period) {
            DB::table('cis_rh_payroll_periods')->insertOrIgnore(['period'=>$period,'opened_by'=>$r->user()->id,'opened_at'=>now()]);
            $this->lockPeriod($period);
        });
        return response()->json(['status'=>'aberto']);
    }

    public function closePeriod(Request $r)
    {
        $this->gate($r);
        $data=$r->validate(['period'=>['required','date_format:Y-m'],'confirm'=>['required','accepted']]);
        $period=$data['period'].'-01';
        DB::transaction(function () use ($r,$period) {
            $this->lockPeriod($period);
            $rows=DB::table('cis_rh_payroll')->where('period',$period);
            abort_unless((clone $rows)->exists(),422,'Abra lançamentos para este mês antes de o fechar.');
            abort_if($rows->where('status','!=','finalizado')->exists(),422,'Finalize todos os lançamentos antes do fecho mensal.');
            DB::table('cis_rh_payroll_periods')->where('period',$period)->update(['closed_at'=>now(),'closed_by'=>$r->user()->id]);
        });
        return response()->json(['status'=>'fechado']);
    }

    public function recalculatePending(Request $r)
    {
        $this->gate($r);
        $d=$r->validate(['period'=>['required','date_format:Y-m'],'after'=>['nullable','integer','min:0']]);
        $period=$d['period'].'-01';
        $ids=DB::table('cis_rh_payroll')->where('period',$period)->where('status','pendente')
            ->where('id','>',$d['after']??0)->orderBy('id')->limit(26)->pluck('id');
        $batch=$ids->take(25);
        $changed=0;
        $skipped=0;
        $issues=[];
        foreach ($batch as $id) {
            try {
                $result=DB::transaction(function () use ($r,$period,$id) {
                    $this->lockPeriod($period);
                    $row=DB::table('cis_rh_payroll')->where('id',$id)->lockForUpdate()->first();
                    if (!$row || $row->status!=='pendente') return 'skipped';
                    if (!is_array(json_decode($row->calculation,true,512,JSON_THROW_ON_ERROR)['amounts']??null)) return 'skipped';
                    $input=json_decode($row->input,true,512,JSON_THROW_ON_ERROR);
                    unset($input['regime'],$input['rate'],$input['contract_id'],$input['amendment_id']);
                    $result=$this->calculate($input);
                    $snapshot=json_encode($result,JSON_THROW_ON_ERROR);
                    $previous=json_decode($row->calculation,true,512,JSON_THROW_ON_ERROR);
                    $comparable=$result;
                    unset($previous['signature'],$comparable['signature']);
                    if ($comparable==$previous) return 'skipped';
                    $version=(int)$row->version+1;
                    DB::table('cis_rh_payroll')->where('id',$id)->update(['version'=>$version,
                        'input'=>json_encode($result['input'],JSON_THROW_ON_ERROR),'calculation'=>$snapshot,'updated_at'=>now()]);
                    $this->event($id,$r,'recalculado',$version,$snapshot);
                    return 'changed';
                },3);
                if ($result==='changed') $changed++; else $skipped++;
            } catch (ValidationException $e) {
                $issues[]=['id'=>$id,'message'=>collect($e->errors())->flatten()->first()??'Cálculo inválido.'];
            } catch (HttpExceptionInterface $e) {
                if ($e->getStatusCode()!==422) throw $e;
                $issues[]=['id'=>$id,'message'=>$e->getMessage()];
            }
        }
        // A verificação também se aplica a meses sem lançamentos pendentes.
        if ($batch->isEmpty()) DB::transaction(fn ()=>$this->lockPeriod($period));
        return response()->json(['changed'=>$changed,'skipped'=>$skipped,'issues'=>$issues,
            'next'=>$ids->count()>25?$batch->last():null]);
    }

    public function restore(Request $r,int $id)
    {
        $this->gate($r);
        $data=$r->validate(['version'=>['required','integer','min:1'],'confirm'=>['required','accepted']]);
        DB::transaction(function () use ($r,$id,$data) {
            $period=DB::table('cis_rh_payroll')->where('id',$id)->value('period');
            abort_unless($period,404,'Lançamento não encontrado.');
            $this->lockPeriod($period);
            $row=DB::table('cis_rh_payroll')->where('id',$id)->lockForUpdate()->first();
            abort_unless($row->status==='alterado'&&(int)$row->version===(int)$data['version'],409,'Só pode repor a versão alterada em análise.');
            $initial=DB::table('cis_rh_payroll_events')->where('payroll_id',$id)->where('version',1)->value('snapshot');
            abort_unless($initial,409,'O lançamento não tem uma versão inicial disponível.');
            $snapshot=json_decode($initial,true,512,JSON_THROW_ON_ERROR);
            $version=(int)$row->version+1;
            DB::table('cis_rh_payroll')->where('id',$id)->update(['status'=>'pendente','version'=>$version,
                'input'=>json_encode($snapshot['input'],JSON_THROW_ON_ERROR),'calculation'=>$initial,'updated_at'=>now()]);
            $this->event($id,$r,'reposto',$version,$initial);
        });
        return response()->json(['status'=>'pendente']);
    }

    private function lockPeriod(string $period): void
    {
        $row=DB::table('cis_rh_payroll_periods')->where('period',$period)->lockForUpdate()->first();
        abort_unless($row,422,'Abra o mês antes de processar a folha.');
        abort_if($row->closed_at!==null,409,'O mês já foi fechado.');
    }

    private function event(int $id,Request $r,string $action,int $version,string $snapshot): void
    {
        DB::table('cis_rh_payroll_events')->insert(['payroll_id'=>$id,'user_id'=>$r->user()->id,
            'action'=>$action,'version'=>$version,'snapshot'=>$snapshot,'created_at'=>now()]);
    }
}
