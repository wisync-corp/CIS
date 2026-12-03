<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\Permissions;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Schema;

final class RhReportsController extends Controller
{
    public function index(Request $r)
    {
        Permissions::require($r->user(),'definicoes');
        abort_unless(Schema::hasTable('cis_rh_payroll')&&Schema::hasTable('cis_rh_payroll_periods'),503,'Esta funcionalidade ainda não está activada. Contacte o suporte técnico.');
        $d=$r->validate(['period'=>['required','date_format:Y-m'],'company'=>['nullable','string','max:80']]);
        $month=CarbonImmutable::createFromFormat('!Y-m-d',$d['period'].'-01');
        $start=$month->toDateString();
        $previous=$month->subMonthNoOverflow()->toDateString();
        $end=$month->endOfMonth()->toDateString();
        $company=$d['company']??'';

        $payroll=DB::table('cis_rh_payroll as p')->join('cis_rh_employees as e','p.employee_id','=','e.id')
            ->when($company!=='',fn ($q)=>$q->where('e.company',$company));
        $summaries=(clone $payroll)->whereIn('p.period',[$start,$previous])
            ->selectRaw("p.period, COUNT(*) AS total,
                SUM(p.status = 'finalizado') AS finalized,
                SUM(p.status = 'alterado') AS modified,
                SUM(p.status = 'pendente') AS pending,
                SUM(CASE WHEN p.status = 'finalizado' THEN CAST(JSON_UNQUOTE(JSON_EXTRACT(p.calculation,'$.amounts.net')) AS DECIMAL(14,2)) ELSE 0 END) AS net,
                SUM(CASE WHEN p.status = 'finalizado' THEN CAST(JSON_UNQUOTE(JSON_EXTRACT(p.calculation,'$.amounts.base')) AS DECIMAL(14,2)) ELSE 0 END) AS base,
                SUM(CASE WHEN p.status = 'finalizado' THEN CAST(JSON_UNQUOTE(JSON_EXTRACT(p.calculation,'$.amounts.total_inss')) AS DECIMAL(14,2)) ELSE 0 END) AS inss,
                SUM(CASE WHEN p.status = 'finalizado' THEN CAST(JSON_UNQUOTE(JSON_EXTRACT(p.calculation,'$.amounts.irps')) AS DECIMAL(14,2)) ELSE 0 END) AS irps")
            ->groupBy('p.period')->get()->keyBy('period');
        $periods=DB::table('cis_rh_payroll_periods')->whereIn('period',[$start,$previous])->pluck('closed_at','period');

        $rows=(clone $payroll)->where('p.period',$start)->orderBy('e.company')->orderBy('e.name')->orderBy('p.id')
            ->paginate(30,['e.code','e.name','e.company','p.id','p.status','p.calculation'])
            ->through(function ($row) {
                $snapshot=json_decode($row->calculation,true,512,JSON_THROW_ON_ERROR);
                $row->amounts=$snapshot['amounts']??null;
                unset($row->calculation);
                return $row;
            });
        $people=DB::table('cis_rh_employees')->when($company!=='',fn ($q)=>$q->where('company',$company));
        $records=DB::table('cis_rh_records as r')->join('cis_rh_employees as e','e.id','=','r.employee_id')
            ->when($company!=='',fn ($q)=>$q->where('e.company',$company));
        $vacations=(clone $records)->where('r.kind','ferias')->where('r.review_status','aprovado')
            ->where('r.reference_date','<=',$end)->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(r.details,'$.end')) >= ?",[$start])->count();

        $debt=(clone $records)->where('r.kind','indemnizacoes')->where('r.reference_date','<=',$end)
            ->where(fn ($q)=>$q->whereNull('r.details->cancelled_at')->orWhere('r.details->cancelled_at','>',$end.' 23:59:59'))
            ->selectRaw("COALESCE(SUM(CAST(JSON_UNQUOTE(JSON_EXTRACT(r.details,'$.amount')) AS DECIMAL(14,2))),0) AS agreed")->first();
        $installments=(clone $records)->where('r.kind','prestacoes')
            ->join('cis_rh_records as parent','parent.id','=','r.parent_id')->where('parent.reference_date','<=',$end)
            ->where(fn ($q)=>$q->whereNull('parent.details->cancelled_at')->orWhere('parent.details->cancelled_at','>',$end.' 23:59:59'))
            ->selectRaw("COALESCE(SUM(CASE WHEN JSON_UNQUOTE(JSON_EXTRACT(r.details,'$.paid_on')) <= ? THEN CAST(JSON_UNQUOTE(JSON_EXTRACT(r.details,'$.amount')) AS DECIMAL(14,2)) ELSE 0 END),0) AS paid,
             COALESCE(SUM(CASE WHEN r.reference_date < ? AND (JSON_EXTRACT(r.details,'$.paid_on') IS NULL OR JSON_UNQUOTE(JSON_EXTRACT(r.details,'$.paid_on')) > ?) THEN CAST(JSON_UNQUOTE(JSON_EXTRACT(r.details,'$.amount')) AS DECIMAL(14,2)) ELSE 0 END),0) AS overdue",
                [$end,$end,$end])->first();
        $balance=number_format((float)$debt->agreed-(float)$installments->paid,2,'.','');
        return response()->json([
            'period'=>$d['period'],'date_end'=>$end,'companies'=>DB::table('cis_rh_employees')->distinct()->orderBy('company')->pluck('company'),
            'current'=>self::summary($summaries->get($start),$start,$periods->get($start)),
            'previous'=>self::summary($summaries->get($previous),$previous,$periods->get($previous)),
            'employees'=>(clone $people)->where('status','activo')->count(),'approved_leave'=>$vacations,
            'indemnities'=>['agreed'=>$debt->agreed,'paid'=>$installments->paid,'balance'=>$balance,'overdue'=>$installments->overdue],
            'rows'=>$rows,
        ])->header('Cache-Control','no-store, private');
    }

    public function document(Request $r)
    {
        Permissions::require($r->user(),'definicoes');
        abort_unless(Schema::hasTable('cis_rh_payroll'),503,'Esta funcionalidade ainda não está activada. Contacte o suporte técnico.');
        $data=$r->validate(['period'=>['required','date_format:Y-m'],'company'=>['nullable','string','max:80'],
            'kind'=>['required','in:salarial,encargos,efectivo,movimentacao,assiduidade,evolucao,indemnizacoes'],'format'=>['nullable','in:docx']]);
        $company=$data['company']??'';
        if (in_array($data['kind'],['efectivo','movimentacao'],true)) {
            return $this->peopleDocument($r,$data,$company);
        }
        $month=CarbonImmutable::parse($data['period'].'-01');
        $from=$month->subMonthNoOverflow()->day(21)->toDateString();
        $to=$month->day(20)->toDateString();
        if ($data['kind']==='evolucao') return $this->costDocument($r,$data,$company,$month);
        if ($data['kind']==='indemnizacoes') return $this->indemnityDocument($r,$data,$company,$month);
        $attendance=$data['kind']==='assiduidade';
        $title=match ($data['kind']) {
            'salarial'=>'Relatório Mensal de Processamento Salarial',
            'assiduidade'=>'Relatório de Assiduidade e Horas Extra',
            default=>'Mapa de Encargos Sociais e Fiscais',
        };
        $labels=match ($data['kind']) {
            'salarial'=>['gross'=>'Vencimento','earnings'=>'Acréscimos','absence_deduction'=>'Desconto por faltas','base'=>'Vencimento base','net'=>'Salário líquido'],
            'assiduidade'=>['days_worked'=>'Dias de trabalho efectivo','hours_worked'=>'Horas de trabalho efectivo',
                'unjustified_absences'=>'Faltas injustificadas (dias)','leave_days'=>'Férias remuneradas (dias)','overtime'=>'Horas extra (MT)'],
            default=>['base'=>'Vencimento base','employee_inss'=>'INSS colaborador','employer_inss'=>'INSS entidade','total_inss'=>'Total INSS','irps'=>'IRPS'],
        };
        $rows=DB::table('cis_rh_payroll as p')->join('cis_rh_employees as e','e.id','=','p.employee_id')
            ->when(Schema::hasColumn('cis_rh_employees','branch_id'),
                fn ($q)=>$q->leftJoin('cis_branches as b','b.id','=','e.branch_id')->leftJoin('cis_rh_departments as d','d.id','=','e.department_id')
                    ->select('b.nome as branch','d.name as department'),
                fn ($q)=>$q->selectRaw('NULL as branch, NULL as department'))
            ->where('p.period',$month->toDateString())->where('p.status','finalizado')
            ->when($company!=='',fn ($q)=>$q->where('e.company',$company))
            ->orderBy('e.company')->orderBy('e.name')->orderBy('p.id')
            ->addSelect('p.calculation','p.input','e.company','e.name','e.code')->get();
        $totals=array_fill_keys(array_keys($labels),0);
        $branches=$departments=$nominal=[];
        $format=static fn (int $cents): string=>number_format($cents/100,2,',',' ');
        foreach ($rows as $row) {
            $snapshot=json_decode($row->calculation,true,512,JSON_THROW_ON_ERROR);
            $amounts=$attendance
                ? json_decode($row->input,true,512,JSON_THROW_ON_ERROR)+['leave_days'=>$snapshot['rules']['paid_leave']['days']??0]
                : ($snapshot['amounts']??[]);
            $values=[];
            foreach ($labels as $key=>$label) {
                $values[$key]=(int)round((float)($amounts[$key]??0)*100);
                $totals[$key]+=$values[$key];
            }
            $branch=$row->branch??($row->company?:'Balcão por atribuir');
            $department=$row->department??'Sem departamento';
            foreach ($values as $key=>$value) {
                $branches[$branch][$key]=($branches[$branch][$key]??0)+$value;
                $departments[$branch][$department][$key]=($departments[$branch][$department][$key]??0)+$value;
            }
            $nominal[]=[$row->code,$row->name,$branch,$department,...array_values(array_map($format,$values))];
        }
        $groupRows=[];
        foreach ($departments as $branch=>$group) {
            foreach ($group as $department=>$values) $groupRows[]=[$branch,$department,...array_values(array_map($format,$values))];
        }
        $byBranch=[];
        foreach ($branches as $branch=>$values) $byBranch[]=[(string)$branch,...array_values(array_map($format,$values))];
        $columns=array_values($labels);
        $tables=[
            ['title'=>'Síntese','columns'=>['Lançamentos finalizados',...$columns],
                'rows'=>[[(string)$rows->count(),...array_values(array_map($format,$totals))]]],
            ['title'=>'Por balcão','columns'=>['Balcão',...$columns],'rows'=>$byBranch],
            ['title'=>'Por departamento','columns'=>['Balcão','Departamento',...$columns],'rows'=>$groupRows],
            ['title'=>'Mapa nominal','columns'=>['Código','Colaborador','Balcão','Departamento',...$columns],'rows'=>$nominal],
        ];
        $meta=['Período de '.CarbonImmutable::parse($from)->format('d/m/Y').' a '.CarbonImmutable::parse($to)->format('d/m/Y'),
            'Âmbito: '.($company?:'Todos os balcões'),$attendance?'Assiduidade dos lançamentos finalizados. Horas extra apresentadas pelo valor registado em MT.':'Valores em MT · apenas lançamentos finalizados',
            'Emitido por '.$r->user()->name.' · '.now('Africa/Maputo')->format('d/m/Y H:i')];
        if (($data['format']??null)==='docx') {
            return \App\Services\RhReportWord::download($title,$meta,$tables,$data['kind'].'-'.$data['period'].'.docx');
        }
        return response()->json(compact('title','meta','tables'))->header('Cache-Control','no-store, private');
    }

    private function costDocument(Request $r,array $data,string $company,CarbonImmutable $month)
    {
        $first=$month->subMonthsNoOverflow(11);
        $months=[];
        for ($i=0;$i<12;$i++) $months[$first->addMonthsNoOverflow($i)->format('Y-m')]=[0,0,0];
        $branches=[];
        $rows=DB::table('cis_rh_payroll as p')->join('cis_rh_employees as e','p.employee_id','=','e.id')
            ->whereBetween('p.period',[$first->toDateString(),$month->toDateString()])->where('p.status','finalizado')
            ->when($company!=='',fn ($q)=>$q->where('e.company',$company))
            ->when(Schema::hasColumn('cis_rh_employees','branch_id'),
                fn ($q)=>$q->leftJoin('cis_branches as b','b.id','=','e.branch_id')->select('b.nome as branch'),
                fn ($q)=>$q->selectRaw('NULL as branch'))
            ->addSelect('p.period','p.calculation','e.company')->orderBy('e.company')->orderBy('p.id')->cursor();
        foreach ($rows as $row) {
            $key=substr($row->period,0,7);
            $branch=$row->branch??($row->company?:'Balcão por atribuir');
            $amounts=json_decode($row->calculation,true,512,JSON_THROW_ON_ERROR)['amounts']??[];
            $salary=self::toCents($amounts['base']??0);
            $inss=self::toCents($amounts['employer_inss']??0);
            foreach ([$salary,$inss,$salary+$inss] as $column=>$value) {
                $months[$key][$column]+=$value;
                $branches[$branch][$column]=($branches[$branch][$column]??0)+$value;
            }
        }
        $monthly=[];
        $previous=null;
        $total=[0,0,0];
        foreach ($months as $key=>$values) {
            foreach ($values as $index=>$value) $total[$index]+=$value;
            $monthly[]=[$key,...array_map(self::money(...),$values),$previous===null?'—':self::money($values[2]-$previous)];
            $previous=$values[2];
        }
        $grouped=[];
        foreach ($branches as $branch=>$values) $grouped[]=[(string)$branch,...array_map(self::money(...),$values)];
        $labels=['Vencimento base','INSS entidade','Custo salarial'];
        $tables=[
            ['title'=>'Síntese dos 12 meses','columns'=>$labels,'rows'=>[array_map(self::money(...),$total)]],
            ['title'=>'Evolução mensal','columns'=>['Mês',...$labels,'Variação do custo'],'rows'=>$monthly],
            ['title'=>'Por balcão','columns'=>['Balcão',...$labels],'rows'=>$grouped],
        ];
        return $this->reportResponse($r,$data,$company,'Relatório de Custos com Pessoal — 12 meses',[
            'Período de '.$first->format('m/Y').' a '.$month->format('m/Y'),
            'Valores em MT · lançamentos finalizados · custo salarial = vencimento base + INSS da entidade empregadora',
        ],$tables);
    }

    private function indemnityDocument(Request $r,array $data,string $company,CarbonImmutable $month)
    {
        $end=$month->endOfMonth()->toDateString();
        $plans=DB::table('cis_rh_records as p')->join('cis_rh_employees as e','p.employee_id','=','e.id')
            ->where('p.kind','indemnizacoes')->where('p.reference_date','<=',$end)
            ->when($company!=='',fn ($q)=>$q->where('e.company',$company))
            ->orderBy('p.reference_date')->orderBy('p.id')->get(['p.id','p.reference_date','p.details','e.code','e.name','e.company']);
        $parts=DB::table('cis_rh_records')->where('kind','prestacoes')->whereIn('parent_id',$plans->pluck('id'))
            ->orderBy('reference_date')->orderBy('id')->get(['parent_id','reference_date','details'])->groupBy('parent_id');
        $planRows=$partRows=[];
        $agreed=$paid=$overdue=0;
        foreach ($plans as $plan) {
            $details=json_decode($plan->details,true,512,JSON_THROW_ON_ERROR);
            $cancelled=isset($details['cancelled_at'])&&substr($details['cancelled_at'],0,10)<=$end;
            $amount=self::toCents($details['amount']);
            $received=0;
            foreach ($parts->get($plan->id,[]) as $part) {
                $item=json_decode($part->details,true,512,JSON_THROW_ON_ERROR);
                $payment=$item['paid_on']??null;
                $settled=$payment!==null&&$payment<=$end;
                $value=self::toCents($item['amount']);
                if ($settled) $received+=$value;
                $late=!$settled&&$part->reference_date<$end;
                if ($late&&!$cancelled) $overdue+=$value;
                $partRows[]=['#'.$plan->id,$plan->name,$part->reference_date,self::money($value),
                    $cancelled?'Anulada':($settled?'Paga':($late?'Em atraso':'Por pagar')),
                    $settled?$payment:'—',$settled?($item['payment_reference']??'—'):'—'];
            }
            $balance=$cancelled?0:$amount-$received;
            if (!$cancelled) {$agreed+=$amount; $paid+=$received;}
            $planRows[]=['#'.$plan->id,$plan->code,$plan->name,$plan->company,$plan->reference_date,
                self::money($amount),self::money($received),self::money($balance),$cancelled?'Anulado':($balance<=0?'Liquidado':'Em pagamento')];
        }
        $tables=[
            ['title'=>'Síntese','columns'=>['Acordado','Pago','Saldo activo','Vencido'],'rows'=>[[self::money($agreed),self::money($paid),self::money($agreed-$paid),self::money($overdue)]]],
            ['title'=>'Planos de indemnização','columns'=>['Plano','Código','Colaborador','Balcão / referência','Data','Total','Pago','Saldo','Estado'],'rows'=>$planRows],
            ['title'=>'Prestações e pagamentos','columns'=>['Plano','Colaborador','Vencimento','Valor','Estado','Pago em','Referência'],'rows'=>$partRows],
        ];
        return $this->reportResponse($r,$data,$company,'Relatório de Indemnizações',[
            'Posição em '.$month->endOfMonth()->format('d/m/Y'),
            'Valores em MT · inclui as prestações futuras dos planos existentes na data de referência',
        ],$tables);
    }

    private static function toCents(mixed $value): int
    {
        return (int)round((float)$value*100);
    }

    private static function money(int $value): string
    {
        return number_format($value/100,2,',',' ');
    }

    private function reportResponse(Request $r,array $data,string $company,string $title,array $meta,array $tables)
    {
        $meta[]='Âmbito: '.($company?:'Todos os balcões');
        $meta[]='Emitido por '.$r->user()->name.' · '.now('Africa/Maputo')->format('d/m/Y H:i');
        if (($data['format']??null)==='docx') {
            return \App\Services\RhReportWord::download($title,$meta,$tables,$data['kind'].'-'.$data['period'].'.docx');
        }
        return response()->json(compact('title','meta','tables'))->header('Cache-Control','no-store, private');
    }

    private function peopleDocument(Request $r,array $data,string $company)
    {
        abort_unless(Schema::hasColumn('cis_rh_employees','profile_encrypted'),503,'Instale a ficha de RH na VPS.');
        $today=CarbonImmutable::now('Africa/Maputo')->startOfDay();
        $year=substr($data['period'],0,4);
        $effective=$data['kind']==='efectivo';
        $title=$effective?'Quadro de Pessoal':'Relatório de Movimentação de Pessoal';
        $meta=[$effective?'Posição em '.$today->format('d/m/Y'):'Ano de referência: '.$year,
            'Âmbito: '.($company?:'Todos os balcões'),'Emitido por '.$r->user()->name.' · '.now('Africa/Maputo')->format('d/m/Y H:i')];
        $employees=DB::table('cis_rh_employees as e')->where('e.admission','<=',$today->toDateString())
            ->when($company!=='',fn ($q)=>$q->where('e.company',$company))
            ->when($effective,fn ($q)=>$q->where('e.status','activo'))
            ->when(Schema::hasColumn('cis_rh_employees','branch_id'),
                fn ($q)=>$q->leftJoin('cis_branches as b','b.id','=','e.branch_id')->leftJoin('cis_rh_departments as d','d.id','=','e.department_id')
                    ->select('b.nome as branch','d.name as department'),
                fn ($q)=>$q->selectRaw('NULL as branch, NULL as department'))
            ->addSelect('e.name','e.code','e.admission','e.company','e.profile_encrypted')->orderBy('e.name')->orderBy('e.id')->get();
        $people=$employees->map(function ($row) {
            $profile=$row->profile_encrypted?json_decode(Crypt::decryptString($row->profile_encrypted),true,512,JSON_THROW_ON_ERROR):[];
            return [
                'code'=>$row->code,'name'=>$row->name,'admission'=>$row->admission,
                'branch'=>$row->branch??($row->company?:'Balcão por atribuir'),
                'department'=>$row->department??($profile['department']??'Sem departamento'),
                'sex'=>$profile['sex']??'Por indicar','contract'=>$profile['contract_type']??'Por indicar',
                'departure'=>$profile['departure']??null,'reason'=>$profile['departure_reason']??'Por indicar',
            ];
        });
        if ($effective) {
            $people=$people->filter(fn ($p)=>$p['departure']===null||$p['departure']>$today->toDateString());
            $people=$people->map(function ($p) use ($today) {
                $years=(int)CarbonImmutable::parse($p['admission'])->diffInYears($today);
                return $p+['years'=>$years,'seniority'=>match (true) {
                    $years<1=>'Menos de 1 ano',$years<5=>'1 a 4 anos',$years<10=>'5 a 9 anos',default=>'10 anos ou mais',
                }];
            });
            $tables=[['title'=>'Síntese','columns'=>['Colaboradores activos'],'rows'=>[[$people->count()]]]];
            foreach (['branch'=>'Balcão','department'=>'Departamento','sex'=>'Sexo','contract'=>'Vínculo','seniority'=>'Antiguidade'] as $key=>$label) {
                $groups=$people->countBy($key)->sortKeys();
                $tables[]=['title'=>$label,'columns'=>[$label,'Colaboradores'],'rows'=>$groups->map(fn ($n,$group)=>[(string)$group,$n])->values()->all()];
            }
            $tables[]=['title'=>'Mapa nominal','columns'=>['Código','Colaborador','Balcão','Departamento','Sexo','Vínculo','Admissão','Anos completos'],
                'rows'=>$people->map(fn ($p)=>[$p['code'],$p['name'],$p['branch'],$p['department'],$p['sex'],$p['contract'],$p['admission'],$p['years']])->values()->all()];
        } else {
            $entries=$people->filter(fn ($p)=>str_starts_with($p['admission'],$year.'-'))->sortBy('admission');
            $exits=$people->filter(fn ($p)=>str_starts_with($p['departure']??'',$year.'-')&&$p['departure']<=$today->toDateString())->sortBy('departure');
            $in=$entries->countBy(fn ($p)=>(int)substr($p['admission'],5,2));
            $out=$exits->countBy(fn ($p)=>(int)substr($p['departure'],5,2));
            $months=[];
            for ($month=1;$month<=12;$month++) {
                $admitted=$in->get($month,0);
                $departed=$out->get($month,0);
                $months[]=[sprintf('%02d/%s',$month,$year),$admitted,$departed,$admitted-$departed];
            }
            $columns=['Código','Colaborador','Balcão','Departamento'];
            $tables=[
                ['title'=>'Síntese','columns'=>['Admissões','Saídas','Saldo'],'rows'=>[[$entries->count(),$exits->count(),$entries->count()-$exits->count()]]],
                ['title'=>'Movimentação por mês','columns'=>['Mês','Admissões','Saídas','Saldo'],'rows'=>$months],
                ['title'=>'Admissões','columns'=>[...$columns,'Data de admissão'],
                    'rows'=>$entries->map(fn ($p)=>[$p['code'],$p['name'],$p['branch'],$p['department'],$p['admission']])->values()->all()],
                ['title'=>'Saídas','columns'=>[...$columns,'Data de saída','Motivo'],
                    'rows'=>$exits->map(fn ($p)=>[$p['code'],$p['name'],$p['branch'],$p['department'],$p['departure'],$p['reason']])->values()->all()],
                ['title'=>'Motivos de saída','columns'=>['Motivo','Saídas'],
                    'rows'=>$exits->countBy('reason')->sortKeys()->map(fn ($n,$reason)=>[(string)$reason,$n])->values()->all()],
            ];
            $meta[]='Movimentos registados no cadastro até à data de emissão.';
        }
        if (($data['format']??null)==='docx') {
            return \App\Services\RhReportWord::download($title,$meta,$tables,$data['kind'].'-'.$year.'.docx');
        }
        return response()->json(compact('title','meta','tables'))->header('Cache-Control','no-store, private');
    }

    private static function summary(?object $row,string $period,?string $closed): array
    {
        return ['period'=>substr($period,0,7),'closed_at'=>$closed,
            'total'=>(int)($row->total??0),'finalized'=>(int)($row->finalized??0),
            'modified'=>(int)($row->modified??0),'pending'=>(int)($row->pending??0),
            'net'=>(string)($row->net??'0.00'),'base'=>(string)($row->base??'0.00'),
            'inss'=>(string)($row->inss??'0.00'),'irps'=>(string)($row->irps??'0.00')];
    }
}
