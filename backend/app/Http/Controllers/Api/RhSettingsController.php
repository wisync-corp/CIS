<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\Permissions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

final class RhSettingsController extends Controller
{
    /**
     * Catálogo das definições de RH (réplica das Configurações do sistema RH, sem os escalões salariais).
     * area: separador do ecrã · type: int|dec|enum|text · range/options: validação · used: já entra no cálculo da folha.
     */
    private const CATALOGUE = [
        // Jornada de trabalho
        'DIAS_SEMANA'=>['label'=>'Dias de trabalho por semana','area'=>'jornada','type'=>'int','range'=>[1,7],'default'=>'5','used'=>false],
        'BASE_HORAS_DIA'=>['label'=>'Horas base do dia','area'=>'jornada','type'=>'dec','range'=>[0.01,24],'default'=>'8','used'=>true],
        'BASE_DIAS_MES'=>['label'=>'Dias base do mês','area'=>'jornada','type'=>'int','range'=>[1,31],'default'=>'30','used'=>true],
        'HORAS_MES'=>['label'=>'Horas mensais de referência','area'=>'jornada','type'=>'dec','range'=>[1,744],'default'=>'240','used'=>false],
        'FERIAS_MODO_AQUISICAO'=>['label'=>'Disponibilização dos dias de férias','area'=>'ferias','type'=>'enum',
            'options'=>['mensal'=>'Apuramento mensal (por defeito)','anual'=>'Crédito no início do ano de serviço'],'default'=>'mensal','used'=>false],
        'DIAS_TRABALHADOS_MODO'=>['label'=>'Preenchimento dos dias trabalhados dos mensalistas','area'=>'jornada','type'=>'enum',
            'options'=>['confirmar'=>'Confirmar os dias manualmente','base_mensal'=>'Pré-preencher dias base nos períodos completos','dias_uteis'=>'Calcular dias úteis pelo calendário de feriados'],'used'=>true],
        // Remunerações e faltas
        'REGIME_PADRAO'=>['label'=>'Regime de pagamento por omissão','area'=>'remuneracoes','type'=>'enum','options'=>['Mensal'=>'Mensal','Diário'=>'Diário','Hora'=>'Hora'],'default'=>'Mensal','used'=>false],
        'SALARIO_DIA_FORMULA'=>['label'=>'Fórmula do salário diário','area'=>'remuneracoes','type'=>'enum',
            'options'=>['base/diasMes'=>'Base ÷ dias de referência','base/30'=>'Base ÷ 30','base/26'=>'Base ÷ 26'],'default'=>'base/diasMes','used'=>false],
        'SALARIO_HORA_FORMULA'=>['label'=>'Fórmula do salário horário','area'=>'remuneracoes','type'=>'enum',
            'options'=>['base/horasMes'=>'Base ÷ horas mensais','diario/horasDia'=>'Valor diário ÷ horas diárias'],'default'=>'diario/horasDia','used'=>false],
        'FALTAS_DESCONTO'=>['label'=>'Desconto das faltas injustificadas','area'=>'remuneracoes','type'=>'enum',
            'options'=>['dia'=>'Descontar o valor diário','hora'=>'Descontar o valor horário'],'default'=>'dia','used'=>false],
        'HORAS_EXTRA_ACRESCIMO'=>['label'=>'Acréscimo das horas extraordinárias (%)','area'=>'remuneracoes','type'=>'dec','range'=>[0,500],'default'=>'50','used'=>false],
        'SUBSIDIOS_TRIBUTAVEIS'=>['label'=>'Subsídios tributáveis','area'=>'remuneracoes','type'=>'enum',
            'options'=>['rubrica'=>'Conforme a rubrica','nao'=>'Não incluir nas simulações'],'default'=>'rubrica','used'=>false],
        'VALOR_HORA'=>['label'=>'Valor por hora (MT)','area'=>'remuneracoes','type'=>'dec','range'=>[0.01,9999999],'used'=>true],
        'VALOR_DIA'=>['label'=>'Valor por dia (MT)','area'=>'remuneracoes','type'=>'dec','range'=>[0.01,9999999],'used'=>true],
        // IRPS e INSS
        'IRPS_BASE'=>['label'=>'Base de referência do escalão de IRPS','area'=>'impostos','type'=>'enum','options'=>['base'=>'Vencimento base (remuneração tributável)'],'default'=>'base','used'=>true],
        'IRPS_ARRED_CASAS'=>['label'=>'Casas decimais de IRPS','area'=>'impostos','type'=>'int','range'=>[0,8],'used'=>true],
        'IRPS_ARRED_METODO'=>['label'=>'Arredondamento do IRPS','area'=>'impostos','type'=>'enum','options'=>['normal'=>'Normal','cima'=>'Por excesso','baixo'=>'Por defeito'],'default'=>'normal','used'=>false],
        'IRPS_DEPENDENTES_MAX'=>['label'=>'Limite de dependentes para IRPS','area'=>'impostos','type'=>'int','range'=>[0,100],'used'=>true],
        'IRPS_ISENCAO_DEPARTAMENTO'=>['label'=>'Departamento com isenção de IRPS','area'=>'impostos','type'=>'text','used'=>true],
        'INSS_CONDICAO_CANALIZAR'=>['label'=>'Condição de canalização do INSS','area'=>'impostos','type'=>'enum','options'=>['Sim'=>'Sim','Não'=>'Não'],'used'=>true],
        'INSS_TAXA_COLAB'=>['label'=>'Taxa de INSS do colaborador (decimal)','area'=>'impostos','type'=>'dec','range'=>[0,1],'used'=>true],
        'INSS_TAXA_EMP'=>['label'=>'Taxa de INSS da empresa (decimal)','area'=>'impostos','type'=>'dec','range'=>[0,1],'used'=>true],
        'INSS_COLAB_ARRED_CASAS'=>['label'=>'Casas decimais de INSS do colaborador','area'=>'impostos','type'=>'int','range'=>[0,8],'used'=>true],
        'INSS_EMP_ARRED_CASAS'=>['label'=>'Casas decimais de INSS da empresa','area'=>'impostos','type'=>'int','range'=>[0,8],'used'=>true],
        'INSS_ARRED_METODO'=>['label'=>'Arredondamento do INSS','area'=>'impostos','type'=>'enum','options'=>['normal'=>'Normal','cima'=>'Por excesso','baixo'=>'Por defeito'],'default'=>'normal','used'=>false],
        'INSS_BASE'=>['label'=>'Base de incidência do INSS','area'=>'impostos','type'=>'enum','options'=>['remuneracao'=>'Remuneração contributiva','base'=>'Vencimento base'],'default'=>'remuneracao','used'=>false],
        'ARRED_CASAS_DEFAULT'=>['label'=>'Casas decimais predefinidas','area'=>'impostos','type'=>'int','range'=>[0,8],'used'=>true],
        // Tipos de contrato (regras de vigência)
        'CONTRATO_REGIME_REFERENCIA'=>['label'=>'Regime de referência dos contratos','area'=>'contratos','type'=>'enum','options'=>['Mensal'=>'Mensal','Diário'=>'Diário','Hora'=>'Hora'],'default'=>'Mensal','used'=>false],
        // Férias
        'FERIAS_DIAS'=>['label'=>'Dias de férias de referência (por ano)','area'=>'ferias','type'=>'int','range'=>[0,366],'default'=>'30','used'=>false],
        'FERIAS_ACUMULACAO'=>['label'=>'Acumulação de férias','area'=>'ferias','type'=>'enum','options'=>['regra'=>'Conforme regra aprovada','nao'=>'Não permitir'],'default'=>'regra','used'=>false],
        'FERIAS_APROVACAO'=>['label'=>'Férias requerem aprovação','area'=>'ferias','type'=>'enum','options'=>['Sim'=>'Sim','Não'=>'Não'],'default'=>'Sim','used'=>false],
    ];

    private static function labels(): array
    {
        return array_map(fn ($c)=>$c['label'],self::CATALOGUE);
    }

    private function authorizeSettings(Request $request): void
    {
        Permissions::require($request->user(),'definicoes');
        abort_unless(Schema::hasTable('cis_rh_parameters') && Schema::hasTable('cis_rh_tax_tables'),
            503,'As Definições de RH ainda não estão activadas. Contacte o suporte técnico.');
    }

    public function index(Request $request)
    {
        $this->authorizeSettings($request);
        $parameters=DB::table('cis_rh_parameters')->orderByDesc('effective_from')->orderByDesc('id')->paginate(30);
        $tables=DB::table('cis_rh_tax_tables')->orderByDesc('effective_from')->orderByDesc('id')->limit(20)->get()
            ->map(function ($row) {
                $row->scales=json_decode($row->scales,true,512,JSON_THROW_ON_ERROR);
                return $row;
            });
        $ids=$parameters->getCollection()->pluck('created_by')->merge($tables->pluck('created_by'))->unique();
        $names=DB::table('users')->whereIn('id',$ids)->pluck('name','id');
        $parameters->through(function ($row) use ($names) {
            $row->author=$names[$row->created_by]??('Utilizador #'.$row->created_by);
            return $row;
        });
        $tables->each(function ($row) use ($names) {
            $row->author=$names[$row->created_by]??('Utilizador #'.$row->created_by);
        });
        $today=now('Africa/Maputo')->toDateString();
        $inForce=DB::table('cis_rh_parameters')->where('effective_from','<=',$today)
            ->where(fn ($q)=>$q->whereNull('effective_to')->orWhere('effective_to','>=',$today))
            ->orderByDesc('effective_from')->orderByDesc('id')->get();
        $current=[];
        foreach (self::CATALOGUE as $code=>$c) {
            $rows=$inForce->where('code',$code);
            $global=$rows->firstWhere('scope','global');
            $next=DB::table('cis_rh_parameters')->where('code',$code)->where('scope','global')->where('effective_from','>',$today)->orderBy('effective_from')->first(['value','effective_from']);
            $current[$code]=['valor'=>$global?->value,'desde'=>$global?->effective_from,'ate'=>$global?->effective_to,
                'especificos'=>$rows->where('scope','!=','global')->unique(fn ($p)=>$p->scope.'|'.$p->company.'|'.$p->category.'|'.$p->employee_code)->count(),
                'proxima'=>$next?['valor'=>$next->value,'desde'=>$next->effective_from]:null];
        }
        $catalogo=[];
        foreach (self::CATALOGUE as $code=>$c) $catalogo[$code]=$c+['options'=>null,'range'=>null,'default'=>null];
        return response()->json(['catalogue'=>self::labels(),'catalogo'=>$catalogo,'vigentes'=>$current,'parameters'=>$parameters,'tax_tables'=>$tables])
            ->header('Cache-Control','no-store, private');
    }

    public function parameter(Request $request)
    {
        $this->authorizeSettings($request);
        $data=$request->validate([
            'code'=>['required','in:'.implode(',',array_keys(self::CATALOGUE))],
            'scope'=>['required','in:global,empresa,categoria,colaborador'],
            'company'=>['required_unless:scope,global','nullable','string','max:80'],
            'category'=>['required_if:scope,categoria','nullable','string','max:80'],
            'employee_code'=>['required_if:scope,colaborador','nullable','string','max:32'],
            'value'=>['required','string','max:100'],
            'effective_from'=>['required','date_format:Y-m-d'],
            'effective_to'=>['nullable','date_format:Y-m-d','after_or_equal:effective_from'],
            'reason'=>['required','string','max:255'],
        ]);
        $value=trim($data['value']);
        $code=$data['code'];
        $def=self::CATALOGUE[$code];
        if ($code==='FERIAS_MODO_AQUISICAO' && $data['scope']!=='global') {
            throw ValidationException::withMessages(['scope'=>'A disponibilização de férias é uma definição geral.']);
        }
        if ($def['type']==='enum') {
            if (!array_key_exists($value,$def['options'])) {
                throw ValidationException::withMessages(['value'=>'Escolha uma das opções: '.implode(', ',array_values($def['options'])).'.']);
            }
        } elseif ($def['type']==='int'||$def['type']==='dec') {
            $value=str_replace(',','.',$value);
            $format=$def['type']==='int'?'/^\d+$/D':'/^\d+(?:\.\d{1,8})?$/D';
            [$min,$max]=$def['range'];
            if (!preg_match($format,$value)||(float)$value<$min||(float)$value>$max) {
                throw ValidationException::withMessages(['value'=>'Indique um valor '.($def['type']==='int'?'inteiro ':'').'entre '.$min.' e '.$max.'.']);
            }
        } elseif ($value==='') {
            throw ValidationException::withMessages(['value'=>'Indique o valor.']);
        }
        $scope=$data['scope'];
        $data['company']=$scope==='global'?'':trim($data['company']);
        $data['category']=$scope==='categoria'?trim($data['category']):'';
        $data['employee_code']=$scope==='colaborador'?trim($data['employee_code']):'';
        $data['value']=$value;
        $this->insertVersion('cis_rh_parameters',$data,$request);
        return response()->json(['saved'=>true],201);
    }

    public function taxTable(Request $request)
    {
        $this->authorizeSettings($request);
        $money=['required','numeric','min:0','max:9999999999','decimal:0,2'];
        $dependent=['present','nullable',...array_slice($money,1)];
        $data=$request->validate([
            'effective_from'=>['required','date_format:Y-m-d'],
            'reason'=>['required','string','max:255'],
            'scales'=>['required','array','min:1','max:100'],
            'scales.*'=>['array:lower,upper,coefficient,d0,d1,d2,d3,d4'],
            'scales.*.lower'=>$money,
            'scales.*.upper'=>['present','nullable','numeric','min:0','max:9999999999','decimal:0,2'],
            'scales.*.coefficient'=>['required','numeric','min:0','max:1','decimal:0,8'],
            'scales.*.d0'=>$dependent,'scales.*.d1'=>$dependent,'scales.*.d2'=>$dependent,'scales.*.d3'=>$dependent,'scales.*.d4'=>$dependent,
        ]);
        $rows=array_values($data['scales']);
        usort($rows,fn ($a,$b)=>(float)$a['lower']<=>(float)$b['lower']);
        $next=0;
        foreach ($rows as $i=>$row) {
            $low=(int)round((float)$row['lower']*100);
            $high=$row['upper']===null?null:(int)round((float)$row['upper']*100);
            $last=$i===count($rows)-1;
            if ($low!==$next||($last!==($high===null))||($high!==null&&$high<$low)) {
                throw ValidationException::withMessages(['scales'=>'Indique escalões contínuos desde zero, sem sobreposição, e deixe o último limite superior em branco.']);
            }
            if ($high!==null) $next=$high+1;
        }
        $data['scales']=json_encode($rows,JSON_THROW_ON_ERROR);
        $this->insertVersion('cis_rh_tax_tables',$data,$request);
        return response()->json(['saved'=>true],201);
    }

    public function effective(Request $request)
    {
        $this->authorizeSettings($request);
        $data=$request->validate([
            'date'=>['required','date_format:Y-m-d'],
            'company'=>['nullable','string','max:80'],
            'category'=>['nullable','string','max:80'],
            'employee_code'=>['nullable','string','max:32'],
        ]);
        return response()->json(self::rulesFor($data['date'],$data['company']??'',$data['category']??'',$data['employee_code']??''))
            ->header('Cache-Control','no-store, private');
    }

    public static function rulesFor(string $date,string $company,string $category,string $employee): array
    {
        $parameters=DB::table('cis_rh_parameters')
            ->where('effective_from','<=',$date)
            ->where(fn ($q)=>$q->whereNull('effective_to')->orWhere('effective_to','>=',$date))
            ->where(function ($q) use ($company,$category,$employee) {
                $q->where('scope','global');
                if ($company==='') return;
                $q->orWhere(fn ($s)=>$s->where('scope','empresa')->where('company',$company));
                if ($category!=='') $q->orWhere(fn ($s)=>$s->where('scope','categoria')->where('company',$company)->where('category',$category));
                if ($employee!=='') $q->orWhere(fn ($s)=>$s->where('scope','colaborador')->where('company',$company)->where('employee_code',$employee));
            })->orderByDesc('effective_from')->orderByDesc('id')->get()
            ->unique(fn ($p)=>$p->code.'|'.$p->scope)->values()
            ->map(fn ($p)=>[
                'Codigo_Parametro'=>$p->code,'Valor'=>$p->value,
                'Tipo_Valor'=>in_array(self::CATALOGUE[$p->code]['type']??'text',['int','dec'],true)?'Decimal':'Texto',
                'Nivel_Aplicacao'=>$p->scope,'Empresa'=>$p->company,'Categoria'=>$p->category,
                'Codigo_Colaborador'=>$p->employee_code,'Vigencia_Inicio'=>$p->effective_from,
                'Vigencia_Fim'=>$p->effective_to,'Versao'=>$p->id,'Estado'=>'Activo',
            ]);
        $table=DB::table('cis_rh_tax_tables')->where('effective_from','<=',$date)->orderByDesc('effective_from')->first();
        $tableId=$table?'IRPS-'.$table->id:null;
        $scales=$table?array_map(fn ($scale)=>[
            'ID_Tabela_Escaloes'=>$tableId,'Limite_Inferior'=>$scale['lower'],'Limite_Superior'=>$scale['upper'],
            'Coeficiente_Adicional'=>$scale['coefficient'],'Dependentes_0'=>$scale['d0'],'Dependentes_1'=>$scale['d1'],
            'Dependentes_2'=>$scale['d2'],'Dependentes_3'=>$scale['d3'],'Dependentes_4_Mais'=>$scale['d4'],
            'Nivel_Aplicacao'=>'Global','Estado'=>'Activo','Vigencia_Inicio'=>$table->effective_from,'Versao'=>$table->id,
        ],json_decode($table->scales,true,512,JSON_THROW_ON_ERROR)):[];
        return ['dataReferencia'=>$date,'contexto'=>['empresa'=>$company,'categoria'=>$category,'codigo'=>$employee],
            'parametros'=>$parameters->all(),'tabelaIRPS'=>$tableId,'escaloes'=>$scales];
    }

    public function calendars(Request $request)
    {
        $this->authorizeSettings($request);
        abort_unless(Schema::hasTable('cis_rh_holiday_calendars'),503,'Esta funcionalidade ainda não está activada. Contacte o suporte técnico.');
        $rows=DB::table('cis_rh_holiday_calendars as c')->leftJoin('users as u','u.id','=','c.created_by')
            ->orderByDesc('c.id')->paginate(20,['c.*','u.name as author'])->through(function ($row) {
                $row->holidays=json_decode($row->holidays,true,512,JSON_THROW_ON_ERROR);
                return $row;
            });
        return response()->json($rows)->header('Cache-Control','no-store, private');
    }

    public function calendar(Request $request)
    {
        $this->authorizeSettings($request);
        abort_unless(Schema::hasTable('cis_rh_holiday_calendars'),503,'Esta funcionalidade ainda não está activada. Contacte o suporte técnico.');
        $d=$request->validate([
            'year'=>['required','integer','between:1900,2200'],
            'company'=>['nullable','string','max:80'],
            'reason'=>['required','string','max:255'],
            'holidays'=>['present','array','max:366'],
            'holidays.*'=>['array:date,name'],
            'holidays.*.date'=>['required','date_format:Y-m-d','distinct'],
            'holidays.*.name'=>['required','string','max:120'],
        ]);
        foreach ($d['holidays'] as $holiday) {
            if (substr($holiday['date'],0,4)!==(string)$d['year']) {
                throw ValidationException::withMessages(['holidays'=>'Todas as datas devem pertencer ao ano do calendário.']);
            }
        }
        $d['company']=trim($d['company']??'');
        $d['holidays']=json_encode(array_values($d['holidays']),JSON_THROW_ON_ERROR);
        $this->insertVersion('cis_rh_holiday_calendars',$d,$request);
        return response()->json(['saved'=>true],201);
    }

    public const CONTRACT_DURATIONS = ['Prazo indeterminado','Prazo certo','Prazo incerto','Estágio','Prestação de serviços'];

    private function contractTypesAvailable(): void
    {
        abort_unless(Schema::hasTable('cis_rh_contract_types'),503,'Esta funcionalidade ainda não está activada. Contacte o suporte técnico.');
    }

    /** Tipos de contrato com a contagem de colaboradores (campo «Tipo de contrato» da ficha). */
    public function contractTypes(Request $request)
    {
        $this->authorizeSettings($request);
        $this->contractTypesAvailable();
        $key=fn ($s)=>mb_strtolower(trim((string)$s));
        $counts=[];$active=0;$without=0;
        if (Schema::hasColumn('cis_rh_employees','profile_encrypted')) {
            foreach (DB::table('cis_rh_employees')->get(['status','profile_encrypted']) as $e) {
                $profile=[];
                if ($e->profile_encrypted) {
                    try { $profile=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($e->profile_encrypted),true,512,JSON_THROW_ON_ERROR)?:[]; } catch (\Throwable) {}
                }
                $isActive=$e->status==='activo';
                if ($isActive) $active++;
                $name=trim((string)($profile['contract_type']??''));
                if ($name==='') { if ($isActive) $without++; continue; }
                $k=$key($name);
                $counts[$k]??=['nome'=>$name,'activos'=>0,'inactivos'=>0];
                $counts[$k][$isActive?'activos':'inactivos']++;
            }
        }
        $types=DB::table('cis_rh_contract_types as t')->leftJoin('users as u','u.id','=','t.created_by')
            ->orderByDesc('t.active')->orderBy('t.name')->get(['t.*','u.name as author'])
            ->map(function ($t) use (&$counts,$key) {
                $c=$counts[$key($t->name)]??['activos'=>0,'inactivos'=>0];
                unset($counts[$key($t->name)]);
                return ['id'=>(int)$t->id,'nome'=>$t->name,'duracao'=>$t->duration,'regime'=>$t->regime,'periodo_experimental'=>$t->trial_days,
                    'activo'=>(bool)$t->active,'motivo'=>$t->reason,'autor'=>$t->author,'criado_em'=>(string)$t->created_at,
                    'activos'=>$c['activos'],'inactivos'=>$c['inactivos'],'origem'=>'definicoes'];
            })->all();
        // Tipos que aparecem nas fichas mas não estão nas Definições.
        foreach ($counts as $c) {
            $types[]=['id'=>null,'nome'=>$c['nome'],'duracao'=>null,'regime'=>null,'periodo_experimental'=>null,'activo'=>true,'motivo'=>null,'autor'=>null,'criado_em'=>null,
                'activos'=>$c['activos'],'inactivos'=>$c['inactivos'],'origem'=>'ficha'];
        }
        return response()->json(['tipos'=>$types,'colaboradores_activos'=>$active,'activos_sem_tipo'=>$without,'duracoes'=>self::CONTRACT_DURATIONS])
            ->header('Cache-Control','no-store, private');
    }

    public function contractType(Request $request)
    {
        $this->authorizeSettings($request);
        $this->contractTypesAvailable();
        $d=$request->validate([
            'nome'=>['required','string','max:60'],
            'duracao'=>['required','in:'.implode(',',self::CONTRACT_DURATIONS)],
            'regime'=>['required','in:Mensal,Diário,Hora'],
            'periodo_experimental'=>['nullable','integer','between:0,180'],
            'motivo'=>['required','string','min:3','max:255'],
        ]);
        $name=preg_replace('/\s+/u',' ',trim($d['nome']));
        $exists=DB::table('cis_rh_contract_types')->get(['name'])->contains(fn ($t)=>mb_strtolower($t->name)===mb_strtolower($name));
        abort_if($exists,409,'Já existe um tipo de contrato «'.$name.'».');
        $id=DB::table('cis_rh_contract_types')->insertGetId(['name'=>$name,'duration'=>$d['duracao'],'regime'=>$d['regime'],
            'trial_days'=>$d['periodo_experimental']??null,'active'=>true,'reason'=>$d['motivo'],'created_by'=>$request->user()->id,
            'created_at'=>now('Africa/Maputo'),'updated_at'=>now('Africa/Maputo')]);
        return response()->json(['id'=>$id],201);
    }

    public function contractTypeState(Request $request,int $id)
    {
        $this->authorizeSettings($request);
        $this->contractTypesAvailable();
        $d=$request->validate(['activo'=>['required','boolean'],'motivo'=>['required','string','min:3','max:255']]);
        $n=DB::table('cis_rh_contract_types')->where('id',$id)->update(['active'=>$d['activo'],'reason'=>$d['motivo'],
            'updated_by'=>$request->user()->id,'updated_at'=>now('Africa/Maputo')]);
        abort_unless($n===1,404,'Tipo de contrato não encontrado.');
        return response()->json(['saved'=>true]);
    }

    /** Histórico de todas as alterações às Definições de RH (mais recentes primeiro). */
    public function history(Request $request)
    {
        $this->authorizeSettings($request);
        $labels=self::labels();
        $names=DB::table('users')->pluck('name','id');
        $who=fn ($id)=>$names[$id]??('Utilizador #'.$id);
        $today=now('Africa/Maputo')->toDateString();
        $items=[];
        $params=DB::table('cis_rh_parameters')->orderBy('effective_from')->orderBy('id')->get();
        $prev=[];
        foreach ($params as $p) {
            $k=$p->code.'|'.$p->scope.'|'.$p->company.'|'.$p->category.'|'.$p->employee_code;
            $scope=['global'=>'Geral','empresa'=>'Empresa','categoria'=>'Categoria','colaborador'=>'Colaborador'][$p->scope]??$p->scope;
            $detail=implode(' · ',array_filter([$p->company,$p->category,$p->employee_code]));
            $items[]=['data'=>(string)$p->created_at,'tipo'=>'Parâmetro','item'=>$labels[$p->code]??$p->code,'ambito'=>$scope.($detail!==''?' · '.$detail:''),
                'anterior'=>$prev[$k]??null,'novo'=>self::display($p->code,$p->value),'vigencia'=>$p->effective_from.($p->effective_to?' a '.$p->effective_to:''),
                'estado'=>$p->effective_from>$today?'agendado':($p->effective_to&&$p->effective_to<$today?'terminado':'em_vigor'),
                'utilizador'=>$who($p->created_by),'motivo'=>$p->reason];
            $prev[$k]=self::display($p->code,$p->value);
        }
        foreach (DB::table('cis_rh_tax_tables')->get() as $t) {
            $items[]=['data'=>(string)$t->created_at,'tipo'=>'Tabela de IRPS','item'=>'Escalões de IRPS','ambito'=>'Geral','anterior'=>null,
                'novo'=>count(json_decode($t->scales,true,512,JSON_THROW_ON_ERROR)).' escalão(ões)','vigencia'=>$t->effective_from,
                'estado'=>$t->effective_from>$today?'agendado':'em_vigor','utilizador'=>$who($t->created_by),'motivo'=>$t->reason];
        }
        if (Schema::hasTable('cis_rh_holiday_calendars')) {
            foreach (DB::table('cis_rh_holiday_calendars')->get() as $c) {
                $items[]=['data'=>(string)$c->created_at,'tipo'=>'Feriados','item'=>'Calendário de '.$c->year,'ambito'=>$c->company!==''?'Empresa · '.$c->company:'Geral',
                    'anterior'=>null,'novo'=>count(json_decode($c->holidays,true,512,JSON_THROW_ON_ERROR)).' feriado(s)','vigencia'=>(string)$c->year,
                    'estado'=>'em_vigor','utilizador'=>$who($c->created_by),'motivo'=>$c->reason];
            }
        }
        if (Schema::hasTable('cis_rh_contract_types')) {
            foreach (DB::table('cis_rh_contract_types')->get() as $t) {
                $items[]=['data'=>(string)$t->created_at,'tipo'=>'Tipo de contrato','item'=>$t->name,'ambito'=>'Geral','anterior'=>null,
                    'novo'=>$t->duration.' · '.$t->regime.($t->active?'':' · desactivado'),'vigencia'=>null,'estado'=>$t->active?'em_vigor':'terminado',
                    'utilizador'=>$who($t->updated_by??$t->created_by),'motivo'=>$t->reason];
            }
        }
        usort($items,fn ($a,$b)=>strcmp($b['data'],$a['data']));
        return response()->json(['historico'=>array_slice($items,0,500)])->header('Cache-Control','no-store, private');
    }

    private static function display(string $code,string $value): string
    {
        return self::CATALOGUE[$code]['options'][$value]??$value;
    }

    private function insertVersion(string $table,array $data,Request $request): void
    {
        try {
            DB::table($table)->insert($data+['created_by'=>$request->user()->id,'created_at'=>now('Africa/Maputo')]);
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            abort(409,'Já existe uma versão para este âmbito e data de início.');
        }
    }
}
