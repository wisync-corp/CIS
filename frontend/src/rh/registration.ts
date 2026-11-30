import {useEffect,useState} from 'react';

const API=import.meta.env.VITE_API_URL||'/api';
type RegistrationOptions={
 branches:{id:number;nome:string}[];
 departments:{id:number;branch_id:number;name:string}[];
 contract_types?:string[];
};

export async function rhRegistrationRequest(token:string,path:string,init:RequestInit={}){
 const response=await fetch(API+'/cis/rh/registos/cadastro/'+path,{
  ...init,headers:{Authorization:'Bearer '+token,Accept:'application/json','Content-Type':'application/json'},
 });
 const body=await response.json();
 if(!response.ok)throw new Error(Object.values(body.errors??{}).flat().join(' ')||body.message||'Não foi possível consultar o cadastro de RH.');
 return body;
}

export function useRhRegistration(token:string){
 const [options,setOptions]=useState<RegistrationOptions|null>(null);
 const [optionsError,setOptionsError]=useState(''),[revision,reload]=useState(0);
 useEffect(()=>{
  const controller=new AbortController();
  setOptionsError('');
  rhRegistrationRequest(token,'opcoes',{signal:controller.signal})
   .then(body=>{if(!controller.signal.aborted)setOptions(body);})
   .catch(err=>{if(!controller.signal.aborted)setOptionsError(err.message);});
  return ()=>controller.abort();
 },[token,revision]);
 return {options,optionsError,refresh:()=>reload(n=>n+1)};
}
