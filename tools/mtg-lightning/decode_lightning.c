/* Native MTG-LI decoder; runtime vendoring is performed by a host runner. */
/* Native cPanel runtime build source; keep this file in the build trigger set. */
#define _GNU_SOURCE
#define _POSIX_C_SOURCE 200809L
#include <netcdf.h>
#include <errno.h>
#include <dirent.h>
#include <math.h>
#include <stdint.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <strings.h>
#include <time.h>
#include <sys/stat.h>
#include <unistd.h>

#define MAX_FLASHES 50000
#define WINDOW 3600.0
#define WEST -5.0
#define EAST 55.0
#define SOUTH -45.0
#define NORTH -20.0

typedef struct { char *id,*key,*time; double lat,lon,rad,epoch; size_t order; int has_rad; } Flash;
static Flash *items=NULL;
static size_t used=0,capacity=0;
static char coverage_start[32]="",coverage_end[32]="";

/* BLAKE2s with digest_size=4, matching hashlib.blake2s(filename, digest_size=4). */
static const uint32_t IV[8]={0x6A09E667,0xBB67AE85,0x3C6EF372,0xA54FF53A,0x510E527F,0x9B05688C,0x1F83D9AB,0x5BE0CD19};
static const uint8_t SIGMA[10][16]={
{0,1,2,3,4,5,6,7,8,9,10,11,12,13,14,15},{14,10,4,8,9,15,13,6,1,12,0,2,11,7,5,3},
{11,8,12,0,5,2,15,13,10,14,3,6,7,1,9,4},{7,9,3,1,13,12,11,14,2,6,5,10,4,0,15,8},
{9,0,5,7,2,4,10,15,14,1,11,12,6,8,3,13},{2,12,6,10,0,11,8,3,4,13,7,5,15,14,1,9},
{12,5,1,15,14,13,4,10,0,7,6,3,9,2,8,11},{13,11,7,14,12,1,3,9,5,0,15,4,8,6,2,10},
{6,15,14,9,11,3,0,8,12,2,13,7,1,4,10,5},{10,2,8,4,7,6,1,5,15,11,9,14,3,12,13,0}};
static uint32_t rr(uint32_t x,int n){return (x>>n)|(x<<(32-n));}
#define G(a,b,c,d,x,y) do{a+=b+(x);d=rr(d^a,16);c+=d;b=rr(b^c,12);a+=b+(y);d=rr(d^a,8);c+=d;b=rr(b^c,7);}while(0)
static void blake4(const uint8_t *p,size_t n,uint8_t out[4]){
 uint32_t h[8];memcpy(h,IV,sizeof h);h[0]^=0x01010004;uint32_t total=0;size_t off=0;
 do{uint8_t block[64]={0};size_t take=n-off;if(take>64)take=64;if(take)memcpy(block,p+off,take);off+=take;total+=(uint32_t)take;
 uint32_t m[16],v[16];for(int i=0;i<16;i++)m[i]=(uint32_t)block[4*i]|((uint32_t)block[4*i+1]<<8)|((uint32_t)block[4*i+2]<<16)|((uint32_t)block[4*i+3]<<24);
 memcpy(v,h,32);memcpy(v+8,IV,32);v[12]^=total;if(off>=n)v[14]=~v[14];
 for(int r=0;r<10;r++){const uint8_t*s=SIGMA[r];G(v[0],v[4],v[8],v[12],m[s[0]],m[s[1]]);G(v[1],v[5],v[9],v[13],m[s[2]],m[s[3]]);G(v[2],v[6],v[10],v[14],m[s[4]],m[s[5]]);G(v[3],v[7],v[11],v[15],m[s[6]],m[s[7]]);G(v[0],v[5],v[10],v[15],m[s[8]],m[s[9]]);G(v[1],v[6],v[11],v[12],m[s[10]],m[s[11]]);G(v[2],v[7],v[8],v[13],m[s[12]],m[s[13]]);G(v[3],v[4],v[9],v[14],m[s[14]],m[s[15]]);}
 for(int i=0;i<8;i++)h[i]^=v[i]^v[i+8];
 }while(off<n);for(int i=0;i<4;i++)out[i]=(uint8_t)(h[0]>>(8*i));
}
static void source_hash(const char*s,char out[9]){uint8_t d[4];blake4((const uint8_t*)s,strlen(s),d);snprintf(out,9,"%02x%02x%02x%02x",d[0],d[1],d[2],d[3]);}
static int text_attr(int id,int var,const char*n,char*b,size_t cap){size_t z=0;if(nc_inq_attlen(id,var,n,&z)!=NC_NOERR||z>=cap||nc_get_att_text(id,var,n,b)!=NC_NOERR)return 0;b[z]=0;return 1;}
static double attr(int id,int var,const char*n,double fallback){double v;return nc_get_att_double(id,var,n,&v)==NC_NOERR?v:fallback;}
static double scale_value(int id,int var,double v){return v*attr(id,var,"scale_factor",1.0)+attr(id,var,"add_offset",0.0);}
static int missing(int id,int var,double raw){
 if(!isfinite(raw))return 1;
 double fill;
 if(nc_get_att_double(id,var,"_FillValue",&fill)==NC_NOERR&&raw==fill)return 1;
 size_t n=0;
 if(nc_inq_attlen(id,var,"missing_value",&n)==NC_NOERR&&n){
  double*a=malloc(n*sizeof *a);
  if(a){if(nc_get_att_double(id,var,"missing_value",a)==NC_NOERR){for(size_t i=0;i<n;i++)if(raw==a[i]){free(a);return 1;}}free(a);}
 }
 int no_fill=0;nc_type type;
 if(nc_inq_vartype(id,var,&type)==NC_NOERR&&nc_inq_var_fill(id,var,&no_fill,NULL)==NC_NOERR&&!no_fill){
  switch(type){
   case NC_BYTE:return raw==NC_FILL_BYTE; case NC_UBYTE:return raw==NC_FILL_UBYTE;
   case NC_SHORT:return raw==NC_FILL_SHORT; case NC_USHORT:return raw==NC_FILL_USHORT;
   case NC_INT:return raw==NC_FILL_INT; case NC_UINT:return raw==NC_FILL_UINT;
   case NC_INT64:return raw==(double)NC_FILL_INT64; case NC_UINT64:return raw==(double)NC_FILL_UINT64;
   case NC_FLOAT:return raw==NC_FILL_FLOAT; case NC_DOUBLE:return raw==NC_FILL_DOUBLE;
   default:break;
  }
 }
 return 0;
}
static int time_origin(const char*u,double*out){
 const char*p=strstr(u,"since");if(!p)return 0;p+=5;while(*p==' ')p++;int y,mo,d,h=0,mi=0;double sec=0;
 if(sscanf(p,"%d-%d-%d %d:%d:%lf",&y,&mo,&d,&h,&mi,&sec)<3)return 0;
 struct tm t={0};t.tm_year=y-1900;t.tm_mon=mo-1;t.tm_mday=d;t.tm_hour=h;t.tm_min=mi;t.tm_sec=(int)sec;
 *out=(double)timegm(&t)+(sec-(int)sec);return 1;
}
static void iso(double e,char out[32]){time_t s=(time_t)floor(e);long long us=llround((e-floor(e))*1000000.0);if(us>=1000000){s++;us-=1000000;}int ms=(int)(us/1000);struct tm t;if(!gmtime_r(&s,&t)||!strftime(out,24,"%Y-%m-%dT%H:%M:%S",&t)){out[0]=0;return;}size_t n=strlen(out);snprintf(out+n,32-n,".%03dZ",ms);}
static int parse_coverage_time(const char *raw, char out[32]) {
 struct tm t={0}; char *end=NULL;
 if(strlen(raw)==14) {
  int y,mo,d,h,mi,s,n=0;
  if(sscanf(raw,"%4d%2d%2d%2d%2d%2d%n",&y,&mo,&d,&h,&mi,&s,&n)!=6||n!=14)return 0;
  t.tm_year=y-1900;t.tm_mon=mo-1;t.tm_mday=d;t.tm_hour=h;t.tm_min=mi;t.tm_sec=s;
 } else {
  end=strptime(raw,"%Y-%m-%dT%H:%M:%SZ",&t);
  if(!end||*end!=0)return 0;
 }
 struct tm expected=t;time_t stamp=timegm(&t);struct tm check;
 if(!gmtime_r(&stamp,&check)||check.tm_year!=expected.tm_year||check.tm_mon!=expected.tm_mon||check.tm_mday!=expected.tm_mday||check.tm_hour!=expected.tm_hour||check.tm_min!=expected.tm_min||check.tm_sec!=expected.tm_sec)return 0;
 return strftime(out,32,"%Y-%m-%dT%H:%M:%SZ",&check)>0;
}
static void coverage(int id,const char*n,char*dst){char b[64],v[32];if(!text_attr(id,NC_GLOBAL,n,b,sizeof b)||!parse_coverage_time(b,v))return;if(!*dst||(strcmp(n,"time_coverage_start")==0?strcmp(v,dst)<0:strcmp(v,dst)>0))strcpy(dst,v);}
static int cmp(const void*a,const void*b){const Flash*x=a,*y=b;if(x->epoch<y->epoch)return 1;if(x->epoch>y->epoch)return -1;return x->order<y->order?-1:x->order>y->order?1:0;}
static int add(Flash f){for(size_t i=0;i<used;i++)if(!strcmp(items[i].key,f.key)){free(f.id);free(f.key);free(f.time);return 1;}if(used>=MAX_FLASHES)return 0;if(used==capacity){size_t c=capacity?capacity*2:1024;Flash*p=realloc(items,c*sizeof *p);if(!p)return 0;items=p;capacity=c;}f.order=used;items[used++]=f;return 1;}
static int flash_id(int id,int var,size_t i,char*out,size_t cap){nc_type t;if(nc_inq_vartype(id,var,&t)!=NC_NOERR)return 0;size_t ix[1]={i};if(t==NC_UINT64){unsigned long long v;if(nc_get_var1_ulonglong(id,var,ix,&v)!=NC_NOERR)return 0;snprintf(out,cap,"%llu",v);}else if(t==NC_INT64){long long v;if(nc_get_var1_longlong(id,var,ix,&v)!=NC_NOERR)return 0;snprintf(out,cap,"%lld",v);}else{double v;if(nc_get_var1_double(id,var,ix,&v)!=NC_NOERR||!isfinite(v))return 0;snprintf(out,cap,"%.0f",v);}return 1;}
static int decode(const char*path,double now){
 int root;if(nc_open(path,NC_NOWRITE,&root)!=NC_NOERR)return 1;coverage(root,"time_coverage_start",coverage_start);coverage(root,"time_coverage_end",coverage_end);
 int data=root,dim=-1;if(nc_inq_ncid(root,"flashes",&data)==NC_NOERR&&nc_inq_dimid(data,"flashes",&dim)!=NC_NOERR)data=root;
 if(nc_inq_dimid(data,"flashes",&dim)!=NC_NOERR){nc_close(root);return 1;}size_t count;if(nc_inq_dimlen(data,dim,&count)!=NC_NOERR){nc_close(root);return 0;}
 int vt,va,vo,vi=-1,vr=-1;if(nc_inq_varid(data,"flash_time",&vt)!=NC_NOERR||nc_inq_varid(data,"latitude",&va)!=NC_NOERR||nc_inq_varid(data,"longitude",&vo)!=NC_NOERR){nc_close(root);return 0;}
 nc_inq_varid(data,"flash_id",&vi);nc_inq_varid(data,"radiance",&vr);
 char units[128]="seconds since 2000-01-01 00:00:00.0";text_attr(data,vt,"units",units,sizeof units);double origin;if(!time_origin(units,&origin)){nc_close(root);return 0;}
 const char*slash=strrchr(path,'/');const char*base=slash?slash+1:path;char hash[9];source_hash(base,hash);
 for(size_t i=0;i<count;i++){size_t ix[1]={i};double tr,la,lo;if(nc_get_var1_double(data,vt,ix,&tr)!=NC_NOERR||nc_get_var1_double(data,va,ix,&la)!=NC_NOERR||nc_get_var1_double(data,vo,ix,&lo)!=NC_NOERR)continue;
 if(missing(data,vt,tr)||missing(data,va,la)||missing(data,vo,lo))continue;
 double epoch=origin+scale_value(data,vt,tr),lat=scale_value(data,va,la),lon=scale_value(data,vo,lo);
 if(epoch<now-WINDOW||epoch>now+60||!isfinite(epoch)||!isfinite(lat)||!isfinite(lon)||lat< -90||lat>90||lon< -180||lon>180||lon<WEST||lon>EAST||lat<SOUTH||lat>NORTH)continue;
 char fid[64];if(vi>=0){if(!flash_id(data,vi,i,fid,sizeof fid))continue;}else snprintf(fid,sizeof fid,"%zu",i);
 Flash f={0};char id[128];snprintf(id,sizeof id,"%s:%s",hash,fid);size_t kl=strlen(base)+strlen(fid)+2;f.id=strdup(id);f.key=malloc(kl);if(f.key)snprintf(f.key,kl,"%s:%s",base,fid);f.time=malloc(32);if(!f.id||!f.key||!f.time){free(f.id);free(f.key);free(f.time);nc_close(root);return 0;}
 iso(epoch,f.time);f.epoch=epoch;f.lat=lat;f.lon=lon;if(vr>=0){double r;if(nc_get_var1_double(data,vr,ix,&r)==NC_NOERR&&!missing(data,vr,r)){f.rad=scale_value(data,vr,r);f.has_rad=isfinite(f.rad);}}
 if(!add(f)){nc_close(root);return 0;}
 }
 nc_close(root);return 1;
}
static char **paths=NULL;static size_t path_count=0,path_capacity=0;
static int collect(const char*dir){DIR*d=opendir(dir);if(!d)return 0;struct dirent*e;int ok=1;while((e=readdir(d))){if(!strcmp(e->d_name,".")||!strcmp(e->d_name,".."))continue;char p[2048];if(snprintf(p,sizeof p,"%s/%s",dir,e->d_name)>=(int)sizeof p){ok=0;break;}struct stat st;if(stat(p,&st))continue;if(S_ISDIR(st.st_mode)){if(!collect(p)){ok=0;break;}}else if(S_ISREG(st.st_mode)){size_t n=strlen(e->d_name);if(n>=3&&(!strcasecmp(e->d_name+n-3,".nc")||(n>=4&&!strcasecmp(e->d_name+n-4,".nc4")))){if(path_count==path_capacity){size_t cap=path_capacity?path_capacity*2:32;char**next=realloc(paths,cap*sizeof *next);if(!next){ok=0;break;}paths=next;path_capacity=cap;}paths[path_count]=strdup(p);if(!paths[path_count]){ok=0;break;}path_count++;}}}closedir(d);return ok;}
static int path_cmp(const void*a,const void*b){return strcmp(*(char*const*)a,*(char*const*)b);}
static int scan(const char*dir,double now){if(!collect(dir))return 0;qsort(paths,path_count,sizeof *paths,path_cmp);int has_body=0;for(size_t i=0;i<path_count;i++){const char*b=strrchr(paths[i],'/');b=b?b+1:paths[i];if(strcasestr(b,"BODY")){has_body=1;break;}}int ok=1;for(size_t i=0;i<path_count;i++){const char*b=strrchr(paths[i],'/');b=b?b+1:paths[i];if(has_body&&!strcasestr(b,"BODY"))continue;if(!decode(paths[i],now)){ok=0;break;}}for(size_t i=0;i<path_count;i++)free(paths[i]);free(paths);paths=NULL;path_count=path_capacity=0;return ok;}
static int ensure_parent(const char*path){char*copy=strdup(path);if(!copy)return 0;char*last=strrchr(copy,'/');if(!last){free(copy);return 1;}if(last==copy){free(copy);return 1;}*last=0;for(char*p=copy+1;*p;p++){if(*p=='/'){*p=0;if(mkdir(copy,0755)&&errno!=EEXIST){free(copy);return 0;}*p='/';}}if(mkdir(copy,0755)&&errno!=EEXIST){free(copy);return 0;}free(copy);return 1;}
static void js(FILE*f,const char*s){fputc('"',f);for(;*s;s++){unsigned char c=(unsigned char)*s;if(c=='"'||c=='\\')fputc('\\',f);if(c<32)fprintf(f,"\\u%04x",c);else fputc(c,f);}fputc('"',f);}
int main(int argc,char**argv){
 const char*input=NULL,*output=NULL;double now=(double)time(NULL);
 for(int i=1;i<argc;i++){if(!strcmp(argv[i],"--input-dir")&&i+1<argc)input=argv[++i];else if(!strcmp(argv[i],"--output")&&i+1<argc)output=argv[++i];else if(!strcmp(argv[i],"--now-utc")&&i+1<argc){int y,mo,d,h,mi,s;struct tm t={0};if(sscanf(argv[++i],"%4d-%2d-%2dT%2d:%2d:%2d",&y,&mo,&d,&h,&mi,&s)!=6)return 2;t.tm_year=y-1900;t.tm_mon=mo-1;t.tm_mday=d;t.tm_hour=h;t.tm_min=mi;t.tm_sec=s;now=(double)timegm(&t);}}
 if(!input||!output){fprintf(stderr,"Usage: %s --input-dir DIR --output FILE [--now-utc ISO]\n",argv[0]);return 2;}
 if(!scan(input,now)){fprintf(stderr,"Native MTG-LI decode failed or exceeded %d detections.\n",MAX_FLASHES);return 1;}
 if(!ensure_parent(output)){perror("output directory");return 1;}qsort(items,used,sizeof *items,cmp);char generated[32];iso(floor(now),generated);char*dot=strchr(generated,'.');if(dot)strcpy(dot,"Z");
 char tmp[2048];snprintf(tmp,sizeof tmp,"%s.tmp.%ld",output,(long)getpid());FILE*f=fopen(tmp,"wb");if(!f){perror("output");return 1;}
 fprintf(f,"{\"schema_version\":1,\"source\":\"EUMETSAT MTG-LI Level 2 Lightning Flashes\",\"collection\":\"EO:EUM:DAT:0691\",\"generated_at\":\"%s\",\"source_coverage_start\":",generated);if(*coverage_start)js(f,coverage_start);else fputs("null",f);fputs(",\"source_coverage_end\":",f);if(*coverage_end)js(f,coverage_end);else fputs("null",f);fprintf(f,",\"window_minutes\":60,\"count\":%zu,\"detections\":[",used);
 for(size_t i=0;i<used;i++){Flash*x=&items[i];if(i)fputc(',',f);fputs("{\"id\":",f);js(f,x->id);fputs(",\"time\":",f);js(f,x->time);fprintf(f,",\"latitude\":%.5f,\"longitude\":%.5f",round(x->lat*1e5)/1e5,round(x->lon*1e5)/1e5);if(x->has_rad)fprintf(f,",\"radiance\":%.15g",x->rad);fputc('}',f);}
 fputs("]}\n",f);int ok=!ferror(f);if(fclose(f)!=0)ok=0;if(!ok||rename(tmp,output)){perror("write output");unlink(tmp);return 1;}
 printf("Decoded %zu observed flashes.\n",used);for(size_t i=0;i<used;i++){free(items[i].id);free(items[i].key);free(items[i].time);}free(items);return 0;
}
