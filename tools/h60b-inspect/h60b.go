package main

import (
	"errors"
	"fmt"
	"math"
	"strings"
	"path/filepath"
	"time"

	"github.com/scigolib/hdf5"
)

type H60BGrid struct {
	Width, Height int
	FullWidth, FullHeight int
	SourceColStart, SourceRowStart int
	RR, Qind []int16
	XAxis, YAxis []float64
	Projection Geostationary
	MissingRR, MissingQind int16
	Scale, Offset float64
	TimestampUTC time.Time
}

type geographicBounds struct { West float64 `json:"west"`; South float64 `json:"south"`; East float64 `json:"east"`; North float64 `json:"north"` }

func LoadH60B(path string) (*H60BGrid,error) { return loadH60B(path,nil) }

func LoadH60BRegion(path string,west,south,east,north float64) (*H60BGrid,error) {
	return loadH60B(path,&geographicBounds{West:west,South:south,East:east,North:north})
}

func loadH60B(path string,bounds *geographicBounds) (*H60BGrid, error) {
	timestamp,_:=parseH60BFilenameTime(path)
	hdfPath, cleanup, err := expandIfGzip(path)
	if err != nil { return nil,err }
	defer cleanup()
	file,err:=hdf5.Open(hdfPath)
	if err!=nil { return nil,fmt.Errorf("open H60B NetCDF-4: %w",err) }
	defer file.Close()

	datasets:=make(map[string]*hdf5.Dataset)
	metas:=make(map[string]metadataReport)
	var walkErr error
	file.Walk(func(path string,obj hdf5.Object) {
		if walkErr!=nil { return }
		ds,ok:=obj.(*hdf5.Dataset); if !ok { return }
		meta,e:=inspectMetadata(path,ds)
		if e!=nil { walkErr=fmt.Errorf("%s: %w",path,e); return }
		datasets[strings.TrimPrefix(path,"/")]=ds
		metas[strings.TrimPrefix(path,"/")]=meta
	})
	if walkErr!=nil { return nil,walkErr }

	findByStandardName:=func(want string) string {
		for name,meta:=range metas {
			if strings.Trim(strings.TrimSpace(meta.Attributes["standard_name"]),"\"'") == want { return name }
		}
		return ""
	}
	rrName,qName:= "rr","qind"
	rrMeta,ok:=metas[rrName]; if !ok { return nil,errors.New("H60B /rr dataset not found") }
	qMeta,ok:=metas[qName]; if !ok { return nil,errors.New("H60B /qind dataset not found") }
	xName,yName:=findByStandardName("projection_x_coordinate"),findByStandardName("projection_y_coordinate")
	if xName=="" { xName=findByStandardName("projection_x_angular_coordinate") }
	if yName=="" { yName=findByStandardName("projection_y_angular_coordinate") }
	if xName=="" { if _,ok:=metas["nx"]; ok { xName="nx" } }
	if yName=="" { if _,ok:=metas["ny"]; ok { yName="ny" } }
	if xName=="" || yName=="" { return nil,errors.New("H60B projection x/y coordinate axes not found") }
	xMeta,yMeta:=metas[xName],metas[yName]
	gridMappingRaw:=strings.Trim(strings.TrimSpace(rrMeta.Attributes["grid_mapping"]),"\"'")
	if gridMappingRaw=="" { return nil,errors.New("H60B rr grid_mapping attribute is missing") }
	gridMappingFields:=strings.Fields(gridMappingRaw)
	gridMapping:=strings.TrimSuffix(gridMappingFields[0],":")
	projMeta,ok:=metas[gridMapping]; if !ok { return nil,fmt.Errorf("H60B grid mapping dataset %q not found",gridMapping) }
	projAttrs:=projMeta.Attributes
	if strings.Trim(strings.TrimSpace(projAttrs["grid_mapping_name"]),"\"'")!="geostationary" {
		return nil,fmt.Errorf("unsupported CF grid_mapping_name %q",projAttrs["grid_mapping_name"])
	}
	if lat0,ok:=parseNumericAttribute(projAttrs["latitude_of_projection_origin"]); ok && math.Abs(lat0)>1e-9 {
		return nil,fmt.Errorf("unsupported geostationary latitude_of_projection_origin %v",lat0)
	}
	readParam:=func(name string)(float64,error) {
		value,ok:=projAttrs[name]; if !ok { return 0,fmt.Errorf("projection attribute %s is missing",name) }
		n,ok:=parseNumericAttribute(value); if !ok { return 0,fmt.Errorf("projection attribute %s is not numeric: %s",name,value) }
		return n,nil
	}
	a,e:=readParam("semi_major_axis"); if e!=nil{return nil,e}
	b,e:=readParam("semi_minor_axis")
	if e!=nil {
		invF,invErr:=readParam("inverse_flattening")
		if invErr!=nil || invF<=0 { return nil,fmt.Errorf("projection requires semi_minor_axis or inverse_flattening") }
		b=a*(1-1/invF)
	}
	h,e:=readParam("perspective_point_height"); if e!=nil{return nil,e}
	lon0,e:=readParam("longitude_of_projection_origin"); if e!=nil{return nil,e}
	sweep:=strings.ToLower(strings.Trim(strings.TrimSpace(projAttrs["sweep_angle_axis"]), "\"'"))
	projection:=Geostationary{SemiMajorAxis:a,SemiMinorAxis:b,PerspectiveHeight:h,LongitudeOfOrigin:lon0,SweepAxis:sweep}
	if e:=projection.validate(); e!=nil{return nil,e}

	rrDims,e:=parseDimensions(rrMeta.Info); if e!=nil{return nil,e}
	qDims,e:=parseDimensions(qMeta.Info); if e!=nil{return nil,e}
	if len(rrDims)!=2 || rrDims[0]!=expectedGridSize || rrDims[1]!=expectedGridSize {
		return nil,fmt.Errorf("rr expected %dx%d y,x grid, got %v",expectedGridSize,expectedGridSize,rrDims)
	}
	if !sameDimensions(rrDims,qDims) { return nil,fmt.Errorf("qind dimensions %v do not match rr %v",qDims,rrDims) }
	fullHeight,fullWidth:=int(rrDims[0]),int(rrDims[1])
	xScale,e:=coordinateAxisScale(xName,xMeta.Attributes["units"],h);if e!=nil{return nil,e}
	yScale,e:=coordinateAxisScale(yName,yMeta.Attributes["units"],h);if e!=nil{return nil,e}
	readAxis:=func(name string,meta metadataReport,expected int,scale float64)([]float64,error) {
		dims,e:=parseDimensions(meta.Info); if e!=nil{return nil,e}
		if len(dims)!=1 || dims[0]!=uint64(expected) {
			return nil,fmt.Errorf("%s coordinate axis dimensions do not match rainfall grid",name)
		}
		data,e:=datasets[name].ReadSlice([]uint64{0},dims); if e!=nil{return nil,e}
		values,e:=numericValues(data); if e!=nil{return nil,e}
		for i:=range values { values[i]*=scale }
		if !validateCoordinateAxis(values){return nil,fmt.Errorf("%s coordinate axis is not strictly monotonic",name)}
		return values,nil
	}
	fullXAxis,e:=readAxis(xName,xMeta,fullWidth,xScale); if e!=nil{return nil,e}
	fullYAxis,e:=readAxis(yName,yMeta,fullHeight,yScale); if e!=nil{return nil,e}
	rowStart,colStart,windowHeight,windowWidth:=0,0,fullHeight,fullWidth
	if bounds!=nil {
		rowStart,colStart,windowHeight,windowWidth,e=projectedSourceWindow(projection,fullXAxis,fullYAxis,*bounds)
		if e!=nil{return nil,e}
	}
	start:=[]uint64{uint64(rowStart),uint64(colStart)}
	count:=[]uint64{uint64(windowHeight),uint64(windowWidth)}
	readIntRaster:=func(name string)([]int16,error) {
		data,e:=datasets[name].ReadSlice(start,count); if e!=nil{return nil,e}
		values,e:=numericInt16Values(data); if e!=nil{return nil,e}
		if len(values)!=windowWidth*windowHeight{return nil,fmt.Errorf("%s returned %d values; expected %d",name,len(values),windowWidth*windowHeight)}
		return values,nil
	}
	parseMissing:=func(attrs map[string]string) int16 {
		for _,key:=range []string{"missing_value","_FillValue"} {
			if value,ok:=attrs[key]; ok { if n,ok:=parseNumericAttribute(value); ok { return int16(n) } }
		}
		return -99
	}
		rr,e:=readIntRaster(rrName); if e!=nil{return nil,e}
	qind,e:=readIntRaster(qName); if e!=nil{return nil,e}
	missingRR,missingQind:=parseMissing(rrMeta.Attributes),parseMissing(qMeta.Attributes)
	if e:=validateH60BNumericGrids(rr,qind,missingRR,missingQind);e!=nil{return nil,e}
	xAxis:=fullXAxis[colStart:colStart+windowWidth]
	yAxis:=fullYAxis[rowStart:rowStart+windowHeight]
	scale,offset:=0.1,0.0
	if v,ok:=rrMeta.Attributes["scale_factor"]; ok { if n,ok:=parseNumericAttribute(v); ok { scale=n } }
	if v,ok:=rrMeta.Attributes["add_offset"]; ok { if n,ok:=parseNumericAttribute(v); ok { offset=n } }
	return &H60BGrid{Width:windowWidth,Height:windowHeight,FullWidth:fullWidth,FullHeight:fullHeight,SourceColStart:colStart,SourceRowStart:rowStart,RR:rr,Qind:qind,XAxis:xAxis,YAxis:yAxis,Projection:projection,
		MissingRR:missingRR,MissingQind:missingQind,Scale:scale,Offset:offset,TimestampUTC:timestamp},nil
}


func parseH60BFilenameTime(path string) (time.Time,bool) {
	base:=filepath.Base(path)
	stem:=strings.TrimSuffix(base,".gz")
	stem=strings.TrimSuffix(stem,".nc")
	parts:=strings.Split(stem,"_")
	if len(parts)!=4 || parts[0]!="h60" || parts[3]!="fdk" { return time.Time{},false }
	t,err:=time.ParseInLocation("20060102_1504",parts[1]+"_"+parts[2],time.UTC)
	if err!=nil { return time.Time{},false }
	return t.UTC(),true
}

func coordinateAxisScale(name,units string,perspectiveHeight float64)(float64,error) {
	units=strings.ToLower(strings.TrimSpace(units))
	switch units {
	case "m","meter","meters","metre","metres": return 1,nil
	case "rad","radian","radians": return perspectiveHeight,nil
	case "degree","degrees","degrees_east","degrees_north": return perspectiveHeight*math.Pi/180,nil
	default: return 0,fmt.Errorf("%s coordinate axis has unsupported units %q",name,units)
	}
}

func validateH60BFrameTimestamp(grid *H60BGrid,expected string) error {
	if expected=="" { return nil }
	if grid==nil { return fmt.Errorf("H60B grid is nil") }
	want,err:=time.Parse(time.RFC3339,expected)
	if err!=nil { return fmt.Errorf("expected frame timestamp must be RFC3339 UTC: %w",err) }
	if grid.TimestampUTC.IsZero() { return fmt.Errorf("H60B source filename does not contain a verifiable observation timestamp") }
	if !grid.TimestampUTC.Equal(want) {
		return fmt.Errorf("H60B observation timestamp %s does not match expected frame %s",grid.TimestampUTC.Format(time.RFC3339),want.UTC().Format(time.RFC3339))
	}
	return nil
}

func validateH60BNumericGrids(rr,qind []int16,missingRR,missingQind int16) error {
	if len(rr)!=len(qind) { return fmt.Errorf("H60B rr/qind sample counts differ") }
	for i,value:=range rr {
		if value!=missingRR && value<0 { return fmt.Errorf("H60B rr contains unexpected negative value %d at index %d",value,i) }
		quality:=qind[i]
		if quality!=missingQind && (quality<0 || quality>100) {
			return fmt.Errorf("H60B qind value %d at index %d is outside 0..100",quality,i)
		}
	}
	return nil
}
