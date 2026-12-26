#define _GNU_SOURCE
#include <netcdf.h>
#include <proj.h>
#include <zlib.h>
#include <stdint.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <math.h>
#include <ctype.h>
#include <time.h>
#include <sys/stat.h>
#include <unistd.h>
#include <limits.h>

#define MAGIC "GIQH60B1"
typedef struct { float lat, lon, rate, qind; } record_t;

static void fail(const char *m) { fprintf(stderr, "H60B native decoder: %s\n", m); exit(1); }
static int attr_double(int ncid, int varid, const char *name, double fallback, double *out) {
  if (nc_get_att_double(ncid, varid, name, out) == NC_NOERR) return 1;
  *out = fallback; return 0;
}
typedef struct { int has_fill; float fill; size_t missing_count; float *missing; } marker_set_t;
static void read_markers(int ncid, int varid, marker_set_t *set) {
  set->has_fill = nc_get_att_float(ncid, varid, "_FillValue", &set->fill) == NC_NOERR;
  if (!set->has_fill) {
    int no_fill = 0; nc_type type;
    if (nc_inq_vartype(ncid, varid, &type) == NC_NOERR) {
      if (type == NC_FLOAT) {
        float value;
        if (nc_inq_var_fill(ncid, varid, &no_fill, &value) == NC_NOERR && !no_fill) {
          set->fill = value; set->has_fill = 1;
        }
      } else if (type == NC_DOUBLE) {
        double value;
        if (nc_inq_var_fill(ncid, varid, &no_fill, &value) == NC_NOERR && !no_fill) {
          set->fill = (float)value; set->has_fill = 1;
        }
      }
    }
  }
  size_t count = 0;
  if (nc_inq_attlen(ncid, varid, "missing_value", &count) == NC_NOERR && count > 0) {
    if (count > 1024) fail("H60B missing_value attribute is unexpectedly large");
    set->missing = malloc(count * sizeof(float));
    if (!set->missing) fail("out of memory reading H60B missing_value markers");
    if (nc_get_att_float(ncid, varid, "missing_value", set->missing) != NC_NOERR) fail("could not read H60B missing_value markers");
    set->missing_count = count;
  }
}
static int invalid_value(float value, const marker_set_t *set) {
  if (set->has_fill && value == set->fill) return 1;
  for (size_t i = 0; i < set->missing_count; i++) if (value == set->missing[i]) return 1;
  return 0;
}
static int64_t observation_epoch(const char *name) {
  const char *p = name;
  while ((p = strchr(p, '_')) != NULL) {
    int y, mo, d, h, mi;
    if (sscanf(p, "_%4d%2d%2d_%2d%2d_", &y, &mo, &d, &h, &mi) == 5) {
      struct tm t = {0}; t.tm_year=y-1900; t.tm_mon=mo-1; t.tm_mday=d; t.tm_hour=h; t.tm_min=mi;
      return (int64_t)timegm(&t);
    }
    p++;
  }
  fail("filename must contain _YYYYMMDD_HHMM_ observation time");
  return 0;
}
static int utc_suffix_only(const char *p) {
  while (isspace((unsigned char)*p)) p++;
  if (*p == '.') {
    p++;
    if (!isdigit((unsigned char)*p)) return 0;
    while (isdigit((unsigned char)*p)) {
      if (*p != '0') return 0;
      p++;
    }
  }
  while (isspace((unsigned char)*p)) p++;
  if (*p == 'Z' || *p == 'z') p++;
  else if (strncmp(p, "UTC", 3) == 0) p += 3;
  else if (strncmp(p, "+00:00", 6) == 0 || strncmp(p, "-00:00", 6) == 0) p += 6;
  while (isspace((unsigned char)*p)) p++;
  return *p == '\0';
}

static int parse_utc_metadata_time(const char *value, int64_t *epoch) {
  static const char *formats[] = {
    "%Y-%m-%dT%H:%M:%S", "%Y-%m-%d %H:%M:%S",
    "%Y%m%dT%H%M%S", "%Y%m%dT%H%M", "%Y%m%d_%H%M",
    "%Y%m%d%H%M%S", "%Y%m%d%H%M"
  };
  for (size_t i = 0; i < sizeof formats / sizeof formats[0]; i++) {
    struct tm parsed = {0};
    char *end = strptime(value, formats[i], &parsed);
    if (!end || !utc_suffix_only(end)) continue;
    parsed.tm_isdst = 0;
    struct tm original = parsed;
    int64_t candidate = (int64_t)timegm(&parsed);
    time_t candidate_time = (time_t)candidate;
    struct tm check;
    if (!gmtime_r(&candidate_time, &check)) continue;
    if (check.tm_year != original.tm_year || check.tm_mon != original.tm_mon ||
        check.tm_mday != original.tm_mday || check.tm_hour != original.tm_hour ||
        check.tm_min != original.tm_min || check.tm_sec != original.tm_sec) continue;
    *epoch = candidate;
    return 1;
  }
  return 0;
}

static int read_text_attribute(int ncid, int varid, const char *name, char *buffer, size_t capacity) {
  nc_type type;
  size_t length = 0;
  if (nc_inq_att(ncid, varid, name, &type, &length) != NC_NOERR || length == 0) return 0;
  if (type == NC_CHAR) {
    if (length >= capacity || nc_get_att_text(ncid, varid, name, buffer) != NC_NOERR) return 0;
    buffer[length] = '\0';
    return 1;
  }
  if (type == NC_STRING && length == 1) {
    char *value = NULL;
    if (nc_get_att_string(ncid, varid, name, &value) != NC_NOERR || !value) return 0;
    size_t copy_length = strnlen(value, capacity - 1);
    memcpy(buffer, value, copy_length);
    buffer[copy_length] = '\0';
    nc_free_string(1, &value);
    return 1;
  }
  return 0;
}

static int time_variable_matches(int ncid, int64_t expected_epoch, int *metadata_found) {
  int varid;
  if (nc_inq_varid(ncid, "time", &varid) != NC_NOERR) return 0;
  nc_type type;
  int dimensions = 0, dimids[NC_MAX_VAR_DIMS];
  if (nc_inq_var(ncid, varid, NULL, &type, &dimensions, dimids, NULL) != NC_NOERR) return 0;
  size_t count = 1;
  for (int i = 0; i < dimensions; i++) {
    size_t length = 0;
    if (nc_inq_dimlen(ncid, dimids[i], &length) != NC_NOERR || length == 0 || count > 1024 / length) return 0;
    count *= length;
  }
  if (count == 0 || count > 1024) return 0;

  if (type == NC_CHAR) {
    if (count >= 256) return 0;
    char value[256] = {0};
    if (nc_get_var_text(ncid, varid, value) != NC_NOERR) return 0;
    int64_t candidate;
    if (!parse_utc_metadata_time(value, &candidate)) return 0;
    *metadata_found = 1;
    return candidate == expected_epoch;
  }
  if (type == NC_STRING && count == 1) {
    char *value = NULL;
    if (nc_get_var_string(ncid, varid, &value) != NC_NOERR || !value) return 0;
    int64_t candidate;
    int parsed = parse_utc_metadata_time(value, &candidate);
    nc_free_string(1, &value);
    if (!parsed) return 0;
    *metadata_found = 1;
    return candidate == expected_epoch;
  }

  char units[256];
  if (!read_text_attribute(ncid, varid, "units", units, sizeof units)) return 0;
  char *since = strstr(units, " since ");
  if (!since) return 0;
  *since = '\0';
  double scale = 0;
  if (strncmp(units, "second", 6) == 0) scale = 1.0;
  else if (strncmp(units, "minute", 6) == 0) scale = 60.0;
  else if (strncmp(units, "hour", 4) == 0) scale = 3600.0;
  else if (strncmp(units, "day", 3) == 0) scale = 86400.0;
  if (scale == 0) return 0;
  int64_t base_epoch;
  if (!parse_utc_metadata_time(since + 7, &base_epoch)) return 0;
  double *values = calloc(count, sizeof(double));
  if (!values) fail("out of memory reading H60B time coordinate");
  int status = nc_get_var_double(ncid, varid, values);
  int matched = 0;
  if (status == NC_NOERR) {
    for (size_t i = 0; i < count; i++) {
      if (!isfinite(values[i])) continue;
      *metadata_found = 1;
      double seconds = values[i] * scale;
      if (seconds < -3155760000.0 || seconds > 3155760000.0) continue;
      double rounded_seconds = round(seconds);
      if (fabs(seconds - rounded_seconds) > 0.000001) continue;
      int64_t candidate = base_epoch + (int64_t)rounded_seconds;
      if (candidate == expected_epoch) { matched = 1; break; }
    }
  }
  free(values);
  return matched;
}

static void verify_observation_metadata(int ncid, int64_t expected_epoch) {
  static const char *attributes[] = {
    "time_coverage_start", "time_coverage_end", "time_coverage_midpoint",
    "observation_time", "nominal_time", "product_time", "valid_time",
    "start_time", "end_time"
  };
  int metadata_found = 0;
  for (size_t i = 0; i < sizeof attributes / sizeof attributes[0]; i++) {
    char value[256];
    int64_t candidate;
    if (read_text_attribute(ncid, NC_GLOBAL, attributes[i], value, sizeof value) &&
        parse_utc_metadata_time(value, &candidate)) {
      metadata_found = 1;
      if (candidate == expected_epoch) return;
    }
  }
  if (time_variable_matches(ncid, expected_epoch, &metadata_found)) return;
  // The H-SAF H60B Product User Manual defines the product observation
  // time in the filename (h60_YYYYMMDD_HHMM_fdk.nc.gz). Some valid NetCDF
  // deliveries do not expose a separate observation-time attribute or CF
  // time coordinate; do not mistake date_created for observation time.
  // When an explicit, recognized observation-time value exists, however, it
  // must match the filename timestamp exactly.
  if (!metadata_found) return;
  fail("NetCDF observation-time metadata does not match the filename timestamp");
}

static void gunzip_file(const char *src, char *dst, size_t cap) {
  snprintf(dst, cap, "/tmp/gaugeiq-h60b-%ld.nc", (long)getpid());
  gzFile in=gzopen(src,"rb"); if(!in) fail("cannot open gzip input");
  FILE *out=fopen(dst,"wb"); if(!out) fail("cannot create temporary NetCDF");
  char buf[1<<16]; int n;
  while((n=gzread(in,buf,sizeof buf))>0) if(fwrite(buf,1,(size_t)n,out)!=(size_t)n) fail("temporary write failed");
  int zerr=Z_OK; gzerror(in,&zerr); gzclose(in);
  if(fclose(out)!=0 || (zerr!=Z_OK && zerr!=Z_STREAM_END)) fail("gzip stream is truncated or corrupt");
}
int main(int argc,char **argv) {
  if(argc!=3 && argc!=4 && argc!=8) {
    fprintf(stderr,"Usage: %s input.nc[.gz] output-directory [threshold-mm-h [min-lon min-lat max-lon max-lat]]\n",argv[0]);
    return 2;
  }
  const char *input=argv[1], *outdir=argv[2];
  double threshold=argc>=4?atof(argv[3]):0.2;
  int has_bounds=argc==8;
  double min_lon=0,min_lat=0,max_lon=0,max_lat=0;
  if(!isfinite(threshold)||threshold<0) fail("invalid rainfall threshold");
  if(has_bounds) {
    char *end=NULL;
    min_lon=strtod(argv[4],&end); if(end==argv[4]||*end!='\0'||!isfinite(min_lon)) fail("invalid minimum longitude");
    min_lat=strtod(argv[5],&end); if(end==argv[5]||*end!='\0'||!isfinite(min_lat)) fail("invalid minimum latitude");
    max_lon=strtod(argv[6],&end); if(end==argv[6]||*end!='\0'||!isfinite(max_lon)) fail("invalid maximum longitude");
    max_lat=strtod(argv[7],&end); if(end==argv[7]||*end!='\0'||!isfinite(max_lat)) fail("invalid maximum latitude");
    if(min_lon < -180 || max_lon > 180 || min_lat < -90 || max_lat > 90 ||
       min_lon >= max_lon || min_lat >= max_lat) fail("invalid geographic clipping bounds");
  }
  struct stat st; if(stat(input,&st)||!S_ISREG(st.st_mode)) fail("input file not found");
  if(mkdir(outdir,0750)!=0 && access(outdir,W_OK)!=0) fail("output directory unavailable");
  int64_t epoch=observation_epoch(strrchr(input,'/')?strrchr(input,'/')+1:input);
  char temp[PATH_MAX]={0}; const char *ncpath=input;
  size_t ilen=strlen(input);
  if(ilen>=3 && strcmp(input+ilen-3,".gz")==0) { gunzip_file(input,temp,sizeof temp); ncpath=temp; }
  int ncid, rrid, qid, nxid, nyid;
  if(nc_open(ncpath,NC_NOWRITE,&ncid)!=NC_NOERR) fail("NetCDF open failed");
  verify_observation_metadata(ncid, epoch);
  if(nc_inq_varid(ncid,"rr",&rrid)||nc_inq_varid(ncid,"qind",&qid)||nc_inq_varid(ncid,"nx",&nxid)||nc_inq_varid(ncid,"ny",&nyid)) fail("required rr/qind/nx/ny variable missing");
  int nd=0, dims[NC_MAX_VAR_DIMS]; nc_inq_var(ncid,rrid,NULL,NULL,&nd,dims,NULL);
  if(nd!=2) fail("rr must be a two-dimensional grid");
  int qnd=0, qdims[NC_MAX_VAR_DIMS], nxnd=0, nynd=0, nxdims[NC_MAX_VAR_DIMS], nydims[NC_MAX_VAR_DIMS];
  nc_inq_var(ncid,qid,NULL,NULL,&qnd,qdims,NULL);
  nc_inq_var(ncid,nxid,NULL,NULL,&nxnd,nxdims,NULL);
  nc_inq_var(ncid,nyid,NULL,NULL,&nynd,nydims,NULL);
  if(qnd!=2||qdims[0]!=dims[0]||qdims[1]!=dims[1]||nxnd!=1||nynd!=1) fail("H60B rr/qind/nx/ny dimensions are inconsistent");
  size_t rows,cols; nc_inq_dimlen(ncid,dims[0],&rows); nc_inq_dimlen(ncid,dims[1],&cols);
  size_t nxlen=0,nylen=0; nc_inq_dimlen(ncid,nxdims[0],&nxlen); nc_inq_dimlen(ncid,nydims[0],&nylen);
  if(nxlen!=cols||nylen!=rows) fail("H60B nx/ny coordinate lengths do not match rr");
  if(rows==0||cols==0||rows>10000||cols>10000||rows>SIZE_MAX/cols) fail("invalid grid dimensions");
  float *rr=malloc(cols*sizeof(float)), *q=malloc(cols*sizeof(float));
  double *nx=malloc(cols*sizeof(double)), *ny=malloc(rows*sizeof(double));
  if(!rr||!q||!nx||!ny) fail("out of memory");
  if(nc_get_var_double(ncid,nxid,nx)||nc_get_var_double(ncid,nyid,ny)) fail("NetCDF coordinate read failed");
  marker_set_t rr_markers={0}, q_markers={0};
  read_markers(ncid,rrid,&rr_markers);
  read_markers(ncid,qid,&q_markers);
  double scale=1,offset=0,height=35785831.0;
  attr_double(ncid,rrid,"scale_factor",1,&scale); attr_double(ncid,rrid,"add_offset",0,&offset);
  attr_double(ncid,NC_GLOBAL,"satellite_altitude",35785831.0,&height);
  size_t plen=0; nc_inq_attlen(ncid,NC_GLOBAL,"gdal_projection",&plen);
  if(plen==0||plen>8192) fail("missing/invalid gdal_projection metadata");
  char *projdef=calloc(plen+1,1); nc_get_att_text(ncid,NC_GLOBAL,"gdal_projection",projdef);
  PJ_CONTEXT *ctx=proj_context_create();
  if(!ctx) fail("cannot initialise PROJ context");
  PJ *tr=proj_create_crs_to_crs(ctx,projdef,"EPSG:4326",NULL);
  if(!tr) fail("cannot create geostationary-to-WGS84 transform");
  PJ *norm=proj_normalize_for_visualization(ctx,tr); if(norm){proj_destroy(tr);tr=norm;}
  size_t wet=0, row_start[2]={0,0}, row_count[2]={1,cols};
  for(size_t r=0;r<rows;r++) {
    row_start[0]=r;
    if(nc_get_vara_float(ncid,rrid,row_start,row_count,rr)||nc_get_vara_float(ncid,qid,row_start,row_count,q)) fail("NetCDF row read failed during validation");
    for(size_t col=0;col<cols;col++) {
      float rate=rr[col]*(float)scale+(float)offset;
      if(!isfinite(rr[col])||invalid_value(rr[col],&rr_markers)||!isfinite(rate)||rate<threshold||
         !isfinite(q[col])||invalid_value(q[col],&q_markers)||q[col]<0) continue;
      PJ_COORD in=proj_coord(nx[col]*height,ny[r]*height,0,0), o=proj_trans(tr,PJ_FWD,in);
      if(isfinite(o.xy.x)&&isfinite(o.xy.y)&&fabs(o.xy.x)<=180&&fabs(o.xy.y)<=90 &&
         (!has_bounds || (o.xy.x>=min_lon && o.xy.x<=max_lon && o.xy.y>=min_lat && o.xy.y<=max_lat))) wet++;
    }
  }
  if(wet>UINT32_MAX) fail("too many wet pixels");
  char archive[PATH_MAX+128], archive_tmp[PATH_MAX+192], latest[PATH_MAX+128], metadata[PATH_MAX+128], raw[PATH_MAX+128];
  char stamp[32]; time_t et=(time_t)epoch; struct tm tmv; gmtime_r(&et,&tmv); strftime(stamp,sizeof stamp,"%Y%m%dT%H%MZ",&tmv);
  int archive_len=snprintf(archive,sizeof archive,"%s/%s.h60b.gz",outdir,stamp);
  if(archive_len<0||(size_t)archive_len>=sizeof archive) fail("timestamped archive path is too long");
  int archive_tmp_len=snprintf(archive_tmp,sizeof archive_tmp,"%s.tmp.%ld",archive,(long)getpid());
  if(archive_tmp_len<0||(size_t)archive_tmp_len>=sizeof archive_tmp) fail("temporary archive path is too long");
  snprintf(latest,sizeof latest,"%s/latest.h60b.gz",outdir);
  snprintf(metadata,sizeof metadata,"%s/latest.json",outdir);
  snprintf(raw,sizeof raw,"%s/.latest-%ld.bin",outdir,(long)getpid());
  FILE *bin=fopen(raw,"wb"); if(!bin) fail("cannot create output archive");
  uint32_t n=(uint32_t)wet;
  if(fwrite(MAGIC,1,8,bin)!=8||fwrite(&epoch,8,1,bin)!=1||fwrite(&n,4,1,bin)!=1) fail("header write failed");
  for(size_t r=0;r<rows;r++) {
    row_start[0]=r;
    if(nc_get_vara_float(ncid,rrid,row_start,row_count,rr)||nc_get_vara_float(ncid,qid,row_start,row_count,q)) fail("NetCDF row read failed during export");
    for(size_t col=0;col<cols;col++) {
      float rate=rr[col]*(float)scale+(float)offset;
      if(!isfinite(rr[col])||invalid_value(rr[col],&rr_markers)||!isfinite(rate)||rate<threshold||
         !isfinite(q[col])||invalid_value(q[col],&q_markers)||q[col]<0) continue;
      PJ_COORD in=proj_coord(nx[col]*height,ny[r]*height,0,0), o=proj_trans(tr,PJ_FWD,in);
      if(!isfinite(o.xy.x)||!isfinite(o.xy.y)||fabs(o.xy.x)>180||fabs(o.xy.y)>90) continue;
      if(has_bounds && (o.xy.x<min_lon || o.xy.x>max_lon || o.xy.y<min_lat || o.xy.y>max_lat)) continue;
      record_t rec={(float)o.xy.y,(float)o.xy.x,rate,q[col]};
      if(fwrite(&rec,sizeof rec,1,bin)!=1) fail("record write failed");
    }
  }
  if(fclose(bin)!=0) fail("binary close failed");
  gzFile gz=gzopen(archive_tmp,"wb6"); if(!gz) fail("cannot create temporary gzip archive");
  bin=fopen(raw,"rb"); if(!bin) fail("cannot reopen archive");
  char buf[1<<16]; size_t nr;
  while((nr=fread(buf,1,sizeof buf,bin))>0) if(gzwrite(gz,buf,(unsigned)nr)!=(int)nr) fail("gzip write failed");
  if(ferror(bin)||fclose(bin)!=0) fail("temporary archive read failed");
  if(gzclose(gz)!=Z_OK) fail("gzip close failed");
  unlink(raw);
  if(rename(archive_tmp,archive)!=0) fail("atomic timestamped archive publish failed");
  char latest_tmp[PATH_MAX+192]; snprintf(latest_tmp,sizeof latest_tmp,"%s.tmp.%ld",latest,(long)getpid());
  FILE *a=fopen(archive,"rb"),*b=fopen(latest_tmp,"wb");
  if(!a||!b) fail("cannot stage latest archive alias");
  while((nr=fread(buf,1,sizeof buf,a))>0) if(fwrite(buf,1,nr,b)!=nr) fail("latest alias write failed");
  if(ferror(a)||fclose(a)!=0||fclose(b)!=0) fail("latest alias copy failed");
  if(rename(latest_tmp,latest)!=0) fail("atomic latest alias publish failed");
  char meta_tmp[PATH_MAX+192]; snprintf(meta_tmp,sizeof meta_tmp,"%s.tmp.%ld",metadata,(long)getpid());
  FILE *m=fopen(meta_tmp,"w"); if(!m) fail("cannot write metadata");
  time_t published_epoch=time(NULL); struct tm published_tm; gmtime_r(&published_epoch,&published_tm);
  char published_at[32]; strftime(published_at,sizeof published_at,"%Y-%m-%dT%H:%M:%SZ",&published_tm);
  char clip_bounds_json[160];
  if(has_bounds) snprintf(clip_bounds_json,sizeof clip_bounds_json,"[%.8f,%.8f,%.8f,%.8f]",min_lon,min_lat,max_lon,max_lat);
  else snprintf(clip_bounds_json,sizeof clip_bounds_json,"null");
  fprintf(m,"{\n  \"source\": \"H-SAF H60B native NetCDF\",\n  \"observation_time\": \"%04d-%02d-%02dT%02d:%02d:00Z\",\n  \"local_published_at\": \"%s\",\n  \"threshold_mm_per_hour\": %.3f,\n  \"wet_pixel_count\": %u,\n  \"record_bytes\": 16,\n  \"clip_bounds\": %s,\n  \"rainfall_variable\": \"rr\",\n  \"quality_variable\": \"qind\",\n  \"rainfall_units\": \"mm/h\",\n  \"quality_units\": \"%%\",\n  \"binary_file\": \"latest.h60b.gz\",\n  \"observation_binary_file\": \"%s\",\n  \"binary_format\": \"GIQH60B1 | uint64_le unix_timestamp | uint32_le count | repeated float32_le latitude, longitude, rr_mm_h, qind_percent\"\n}\n",tmv.tm_year+1900,tmv.tm_mon+1,tmv.tm_mday,tmv.tm_hour,tmv.tm_min,published_at,threshold,n,clip_bounds_json,stamp);
  fclose(m); if(rename(meta_tmp,metadata)) fail("atomic metadata publish failed");
  printf("Published %s: %u wet pixels\n",archive,n);
  nc_close(ncid); if(temp[0]) unlink(temp);
  free(rr_markers.missing);free(q_markers.missing);
  free(rr);free(q);free(nx);free(ny);free(projdef);proj_destroy(tr);proj_context_destroy(ctx);
  return 0;
}
