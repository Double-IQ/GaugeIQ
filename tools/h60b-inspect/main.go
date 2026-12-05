package main

import (
	"compress/gzip"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"math"
	"os"
	"reflect"
	"regexp"
	"strconv"
	"strings"
	"time"

	"github.com/scigolib/hdf5"
)

const (
	expectedGridSize = 3712
	maxExpandedBytes = 512 << 20
)

type metadataReport struct {
	Path       string            `json:"path"`
	Info       string            `json:"info"`
	Dimensions []uint64          `json:"dimensions,omitempty"`
	Attributes map[string]string `json:"attributes"`
	NumericValues []float64 `json:"numeric_values,omitempty"`
}

type datasetReport struct {
	Path       string            `json:"path"`
	Info       string            `json:"info"`
	Dimensions []uint64          `json:"dimensions"`
	Attributes map[string]string `json:"attributes"`
	RawCount   int               `json:"raw_count"`
	ValidCount int               `json:"valid_count"`
	Missing    int64             `json:"missing_value"`
	RawMin     *float64          `json:"raw_min,omitempty"`
	RawMax     *float64          `json:"raw_max,omitempty"`
	ScaledMin  *float64          `json:"scaled_min,omitempty"`
	ScaledMax  *float64          `json:"scaled_max,omitempty"`
	Scale      float64           `json:"scale_factor"`
	Offset     float64           `json:"add_offset"`
}

var dimensionsPattern = regexp.MustCompile(`(?i)(?:Dimensions:\s*|dims=|[0-9]+D array\s*)(?:\[([^\]]+)\]|\(([^)]+)\))`)
var numericAttributePattern = regexp.MustCompile(`[-+]?(?:[0-9]+\.?[0-9]*|\.[0-9]+)(?:[eE][-+]?[0-9]+)?`)

func main() {
	if len(os.Args) == 3 && os.Args[1] == "info" {
		infoCommand(os.Args[2])
		return
	}
	if len(os.Args) == 7 && os.Args[1] == "render" {
		renderCommand(os.Args[2], os.Args[3], os.Args[4], os.Args[5], os.Args[6])
		return
	}
	if (len(os.Args) == 10 || len(os.Args) == 11) && os.Args[1] == "render-bounds" {
		expected:=""
		if len(os.Args)==11 { expected=os.Args[10] }
		renderBoundsCommand(os.Args[2],os.Args[3],os.Args[4],os.Args[5],os.Args[6],os.Args[7],os.Args[8],os.Args[9],expected)
		return
	}
	if len(os.Args) != 2 {
		fail("usage: h60b-inspect <file.nc|file.nc.gz> | h60b-inspect info <file.nc|file.nc.gz> | h60b-inspect render <file.nc|file.nc.gz> <z> <x> <y> <out.png> | h60b-inspect render-bounds <file.nc|file.nc.gz> <west> <south> <east> <north> <minZoom> <maxZoom> <outDir> [expectedTimestampUTC]")
	}
	path := os.Args[1]
	hdfPath, cleanup, err := expandIfGzip(path)
	if err != nil {
		fail(err.Error())
	}
	defer cleanup()

	file, err := hdf5.Open(hdfPath)
	if err != nil {
		fail("open NetCDF-4/HDF5: " + err.Error())
	}
	defer file.Close()

	reports := make(map[string]datasetReport)
	metadata := make(map[string]metadataReport)
	groupMetadata := make(map[string]map[string]string)
	var readErr error
	file.Walk(func(path string, obj hdf5.Object) {
		if readErr != nil {
			return
		}
		if group, ok := obj.(*hdf5.Group); ok {
			attrs, err := group.Attributes()
			if err != nil { readErr = fmt.Errorf("%s group attributes: %w", path, err); return }
			values := make(map[string]string)
			for _, attr := range attrs {
				value, err := attr.ReadValue()
				if err != nil { values[attr.Name] = "<unsupported>"; continue }
				values[attr.Name] = fmt.Sprint(value)
			}
			groupMetadata[path] = values
			return
		}
		ds, ok := obj.(*hdf5.Dataset)
		if !ok { return }
		name := strings.TrimPrefix(path, "/")
		meta, metaErr := inspectMetadata(path, ds)
		if metaErr != nil {
			readErr = fmt.Errorf("%s metadata: %w", path, metaErr)
			return
		}
		if name != "rr" && name != "qind" {
			// Small 1-D coordinate arrays (commonly x/y) are essential for
			// reconstructing the native geostationary grid. Never load other
			// large datasets into memory during metadata inventory.
			if len(meta.Dimensions) == 1 && meta.Dimensions[0] <= 10000 {
				count := uint64(1)
				for _, dim := range meta.Dimensions { count *= dim }
				if count <= 10000 {
					data, err := ds.ReadSlice(make([]uint64, len(meta.Dimensions)), meta.Dimensions)
					if err != nil { readErr = fmt.Errorf("%s coordinate values: %w", path, err); return }
					values, err := numericValues(data)
					if err != nil { readErr = fmt.Errorf("%s coordinate values: %w", path, err); return }
					meta.NumericValues = values
				}
			}
			metadata[path] = meta
			return
		}
		report, err := inspectDataset(path, ds)
		if err != nil {
			readErr = fmt.Errorf("%s: %w", path, err)
			return
		}
		reports[name] = report
	})
	if readErr != nil {
		fail(readErr.Error())
	}
	for _, required := range []string{"rr", "qind"} {
		if _, ok := reports[required]; !ok {
			fail("required H60B dataset not found: /" + required)
		}
	}
	if !sameDimensions(reports["rr"].Dimensions, reports["qind"].Dimensions) {
		fail("rr and qind dimensions do not match")
	}
	if len(reports["rr"].Dimensions) != 2 ||
		reports["rr"].Dimensions[0] != expectedGridSize ||
		reports["rr"].Dimensions[1] != expectedGridSize {
		fail(fmt.Sprintf("unexpected H60B y,x grid dimensions: %v", reports["rr"].Dimensions))
	}

	result := struct {
		Product    string                   `json:"product"`
		Format     string                   `json:"format"`
		DimensionOrder string               `json:"dimension_order"`
		Datasets   map[string]datasetReport `json:"datasets"`
		OtherDatasets map[string]metadataReport `json:"other_datasets"`
		Groups map[string]map[string]string `json:"groups"`
		Validation string                   `json:"validation"`
	}{
		Product: "H SAF H60B instantaneous rainfall rate",
		Format: "NetCDF-4/HDF5",
		DimensionOrder: "y,x",
		Datasets: reports,
		OtherDatasets: metadata,
		Groups: groupMetadata,
		Validation: "structure and numeric decoding passed; geolocation/orientation and satellite-image comparison still require independent validation",
	}
	enc := json.NewEncoder(os.Stdout)
	enc.SetIndent("", "  ")
	if err := enc.Encode(result); err != nil {
		fail(err.Error())
	}
}

func infoCommand(path string) {
	hdfPath,cleanup,err:=expandIfGzip(path)
	if err!=nil{fail(err.Error())}
	defer cleanup()
	file,err:=hdf5.Open(hdfPath)
	if err!=nil{fail(err.Error())}
	defer file.Close()
	file.Walk(func(path string,obj hdf5.Object){
		if ds,ok:=obj.(*hdf5.Dataset);ok{
			info,err:=ds.Info()
			if err!=nil{fmt.Fprintf(os.Stdout,"%s: info error: %v\n",path,err);return}
			fmt.Fprintf(os.Stdout,"%s: %s\n",path,info)
		}
	})
}

func renderBoundsCommand(path,westArg,southArg,eastArg,northArg,minZoomArg,maxZoomArg,outDir,expectedTimestamp string) {
	parseFloatArg:=func(label,value string) float64 { n,err:=strconv.ParseFloat(value,64);if err!=nil{fail("invalid "+label+": "+value)};return n }
	parseIntArg:=func(label,value string) int { n,err:=strconv.Atoi(value);if err!=nil{fail("invalid "+label+": "+value)};return n }
	west,south,east,north:=parseFloatArg("west",westArg),parseFloatArg("south",southArg),parseFloatArg("east",eastArg),parseFloatArg("north",northArg)
	minZoom,maxZoom:=parseIntArg("minZoom",minZoomArg),parseIntArg("maxZoom",maxZoomArg)
	if err:=invalidateH60BFrameManifest(outDir);err!=nil{fail(err.Error())}
	loadStart:=time.Now()
	grid,err:=LoadH60BRegion(path,west,south,east,north);if err!=nil{fail(err.Error())}
	if err:=validateH60BFrameTimestamp(grid,expectedTimestamp);err!=nil{fail(err.Error())}
	loadDuration:=time.Since(loadStart)
	renderStart:=time.Now()
	count,err:=RenderH60BBounds(grid,west,south,east,north,minZoom,maxZoom,outDir,0)
	if err!=nil{fail(err.Error())}
	frameTime:="unknown";if !grid.TimestampUTC.IsZero(){frameTime=grid.TimestampUTC.Format(time.RFC3339)}
	fmt.Fprintf(os.Stderr,"rendered %d native H60B XYZ tiles for %s into %s (load %s, render %s)\n",count,frameTime,outDir,loadDuration,time.Since(renderStart))
}

func renderCommand(path, zArg, xArg, yArg, output string) {
	parseTile := func(label, value string) int {
		n, err := strconv.Atoi(value)
		if err != nil || n < 0 { fail("invalid "+label+" tile coordinate: "+value) }
		return n
	}
	z,x,y:=parseTile("zoom",zArg),parseTile("x",xArg),parseTile("y",yArg)
	grid,err:=LoadH60B(path)
	if err!=nil { fail(err.Error()) }
	pngBytes,err:=RenderH60BXYZ(grid.RR,grid.Qind,grid.Width,grid.Height,grid.XAxis,grid.YAxis,grid.Projection,z,x,y,grid.MissingRR,grid.MissingQind,0,grid.Scale,grid.Offset)
	if err!=nil { fail(err.Error()) }
	if err:=os.WriteFile(output,pngBytes,0644); err!=nil { fail("write output tile: "+err.Error()) }
	fmt.Fprintf(os.Stderr,"wrote native H60B tile z=%d x=%d y=%d to %s\n",z,x,y,output)
}

func inspectMetadata(path string, ds *hdf5.Dataset) (metadataReport, error) {
	info, err := ds.Info()
	if err != nil { return metadataReport{}, err }
	dims, dimErr := parseDimensions(info)
	attrs := make(map[string]string)
	names, err := ds.ListAttributes()
	if err != nil { return metadataReport{}, err }
	for _, name := range names {
		value, err := ds.ReadAttribute(name)
		if err != nil {
			// Some NetCDF-4/HDF5 readers expose small integer attributes
			// (for example int8/int16 missing_value) through a datatype class
			// this library cannot decode. Preserve a non-numeric marker so the
			// product-defined fallback can be applied without parsing error text.
			attrs[name] = "<unsupported>"
			continue
		}
		attrs[name] = fmt.Sprint(value)
	}
	if dimErr != nil { dims = nil }
	return metadataReport{Path:path, Info:info, Dimensions:dims, Attributes:attrs}, nil
}

func inspectDataset(path string, ds *hdf5.Dataset) (datasetReport, error) {
	meta, err := inspectMetadata(path, ds)
	if err != nil { return datasetReport{}, err }
	info, dims, attrs := meta.Info, meta.Dimensions, meta.Attributes
	if dims == nil { return datasetReport{}, errors.New("dataset dimensions missing from HDF5 metadata") }
	count := uint64(1)
	for _, dim := range dims {
		if dim == 0 || count > maxExpandedBytes/8/dim {
			return datasetReport{}, errors.New("dataset dimensions exceed safety limit")
		}
		count *= dim
	}
	data, err := ds.ReadSlice(make([]uint64, len(dims)), dims)
	if err != nil {
		return datasetReport{}, fmt.Errorf("read numeric data: %w", err)
	}
	valueCount, err := numericValueCount(data)
	if err != nil { return datasetReport{}, err }
	if uint64(valueCount) != count { return datasetReport{}, fmt.Errorf("read %d values; expected %d", valueCount, count) }

	missing := int64(-99) // H SAF's post-2025 H60B encoding; file attributes override this.
	if v, ok := attrs["missing_value"]; ok {
		if parsed, ok := parseNumericAttribute(v); ok { missing = int64(parsed) }
	} else if v, ok := attrs["_FillValue"]; ok {
		if parsed, ok := parseNumericAttribute(v); ok { missing = int64(parsed) }
	}
	scale, offset := 1.0, 0.0
	if v, ok := attrs["scale_factor"]; ok {
		if parsed, ok := parseNumericAttribute(v); ok { scale = parsed }
	}
	if v, ok := attrs["add_offset"]; ok {
		if parsed, ok := parseNumericAttribute(v); ok { offset = parsed }
	}
	report := datasetReport{
		Path: path, Info: info, Dimensions: dims, Attributes: attrs,
		RawCount: valueCount, Missing: missing, Scale: scale, Offset: offset,
	}
	err = forEachNumericValue(data, func(raw float64) {
		if raw == float64(missing) { return }
		rate := raw*scale + offset
		if report.ValidCount == 0 {
			rawLo, rawHi, rateLo, rateHi := raw, raw, rate, rate
			report.RawMin, report.RawMax = &rawLo, &rawHi
			report.ScaledMin, report.ScaledMax = &rateLo, &rateHi
		} else {
			if raw < *report.RawMin { v := raw; report.RawMin = &v }
			if raw > *report.RawMax { v := raw; report.RawMax = &v }
			if rate < *report.ScaledMin { v := rate; report.ScaledMin = &v }
			if rate > *report.ScaledMax { v := rate; report.ScaledMax = &v }
		}
		report.ValidCount++
	})
	if err != nil { return datasetReport{}, err }
	return report, nil
}

func parseNumericAttribute(value string) (float64, bool) {
	match := numericAttributePattern.FindString(value)
	if match == "" { return 0, false }
	parsed, err := strconv.ParseFloat(match, 64)
	return parsed, err == nil
}

func parseDimensions(info string) ([]uint64, error) {
	match := dimensionsPattern.FindStringSubmatch(info)
	if len(match) != 3 {
		return nil, errors.New("dataset dimensions missing from HDF5 metadata")
	}
	raw := match[1]
	if raw == "" { raw = match[2] }
	parts := strings.Fields(strings.ReplaceAll(strings.ReplaceAll(strings.ToLower(raw), ",", " "), "x", " "))
	dims := make([]uint64, 0, len(parts))
	for _, part := range parts {
		part = strings.Trim(part, ",")
		n, err := strconv.ParseUint(part, 10, 64)
		if err != nil { return nil, fmt.Errorf("invalid dataset dimension %q", part) }
		dims = append(dims, n)
	}
	return dims, nil
}

func numericInt16Values(value any) ([]int16, error) {
	v:=reflect.ValueOf(value)
	if v.Kind()!=reflect.Slice { return nil,fmt.Errorf("unsupported HDF5 numeric result type %T",value) }
	out:=make([]int16,v.Len())
	for i:=0;i<v.Len();i++ {
		item:=v.Index(i)
		var n int64
		switch item.Kind() {
		case reflect.Int8,reflect.Int16,reflect.Int32,reflect.Int64,reflect.Int:
			n=item.Int()
		case reflect.Uint8,reflect.Uint16,reflect.Uint32,reflect.Uint64,reflect.Uint:
			u:=item.Uint()
			if u>32767 { return nil,fmt.Errorf("value %d exceeds int16 range",u) }
			n=int64(u)
		case reflect.Float32,reflect.Float64:
			f:=item.Float()
			if math.IsNaN(f) || math.IsInf(f,0) || math.Trunc(f)!=f { return nil,fmt.Errorf("non-integer value %v in H60B integer grid",f) }
			n64:=int64(f)
			if float64(n64)!=f { return nil,fmt.Errorf("value %v exceeds int64 range",f) }
			n=n64
		default:
			return nil,fmt.Errorf("unsupported HDF5 integer element type %s",item.Kind())
		}
		if n < -32768 || n > 32767 { return nil,fmt.Errorf("value %d exceeds int16 range",n) }
		out[i]=int16(n)
	}
	return out,nil
}

func numericValueCount(value any) (int, error) {
	v := reflect.ValueOf(value)
	if v.Kind() != reflect.Slice { return 0, fmt.Errorf("unsupported HDF5 numeric result type %T", value) }
	return v.Len(), nil
}

func forEachNumericValue(value any, visit func(float64)) error {
	v := reflect.ValueOf(value)
	if v.Kind() != reflect.Slice { return fmt.Errorf("unsupported HDF5 numeric result type %T", value) }
	for i := 0; i < v.Len(); i++ {
		item := v.Index(i)
		switch item.Kind() {
		case reflect.Int8, reflect.Int16, reflect.Int32, reflect.Int64, reflect.Int:
			visit(float64(item.Int()))
		case reflect.Uint8, reflect.Uint16, reflect.Uint32, reflect.Uint64, reflect.Uint:
			visit(float64(item.Uint()))
		case reflect.Float32, reflect.Float64:
			visit(item.Float())
		default:
			return fmt.Errorf("unsupported HDF5 element type %s", item.Kind())
		}
	}
	return nil
}

func numericValues(value any) ([]float64, error) {
	if values, ok := value.([]float64); ok {
		return values, nil
	}
	v := reflect.ValueOf(value)
	if v.Kind() != reflect.Slice {
		return nil, fmt.Errorf("unsupported HDF5 numeric result type %T", value)
	}
	out := make([]float64, v.Len())
	for i := 0; i < v.Len(); i++ {
		item := v.Index(i)
		switch item.Kind() {
		case reflect.Int8, reflect.Int16, reflect.Int32, reflect.Int64, reflect.Int:
			out[i] = float64(item.Int())
		case reflect.Uint8, reflect.Uint16, reflect.Uint32, reflect.Uint64, reflect.Uint:
			out[i] = float64(item.Uint())
		case reflect.Float32, reflect.Float64:
			out[i] = item.Float()
		default:
			return nil, fmt.Errorf("unsupported HDF5 element type %s", item.Kind())
		}
	}
	return out, nil
}

func sameDimensions(a, b []uint64) bool {
	if len(a) != len(b) { return false }
	for i := range a { if a[i] != b[i] { return false } }
	return true
}

func expandIfGzip(path string) (string, func(), error) {
	input, err := os.Open(path)
	if err != nil { return "", func(){}, err }
	magic := make([]byte, 2)
	_, readErr := io.ReadFull(input, magic)
	if readErr != nil && readErr != io.EOF && readErr != io.ErrUnexpectedEOF {
		input.Close()
		return "", func(){}, readErr
	}
	if magic[0] != 0x1f || magic[1] != 0x8b {
		input.Close()
		return path, func(){}, nil
	}
	if _, err := input.Seek(0, io.SeekStart); err != nil {
		input.Close()
		return "", func(){}, err
	}
	gz, err := gzip.NewReader(input)
	if err != nil { input.Close(); return "", func(){}, err }
	tmp, err := os.CreateTemp("", "gaugeiq-h60b-*.nc")
	if err != nil { gz.Close(); input.Close(); return "", func(){}, err }
	written, copyErr := io.Copy(tmp, io.LimitReader(gz, maxExpandedBytes+1))
	closeGZErr, closeTmpErr, closeInputErr := gz.Close(), tmp.Close(), input.Close()
	if copyErr != nil || closeGZErr != nil || closeTmpErr != nil || closeInputErr != nil {
		os.Remove(tmp.Name())
		return "", func(){}, errors.Join(copyErr, closeGZErr, closeTmpErr, closeInputErr)
	}
	if written > maxExpandedBytes {
		os.Remove(tmp.Name())
		return "", func(){}, fmt.Errorf("expanded NetCDF exceeds %d-byte safety limit", maxExpandedBytes)
	}
	return tmp.Name(), func(){ _ = os.Remove(tmp.Name()) }, nil
}

func fail(message string) {
	fmt.Fprintln(os.Stderr, "h60b-inspect:", message)
	os.Exit(1)
}
