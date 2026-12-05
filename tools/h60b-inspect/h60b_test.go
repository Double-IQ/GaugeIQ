package main

import (
	"math"
	"testing"
	"time"
)

func TestParseH60BFilenameTime(t *testing.T) {
	got,ok:=parseH60BFilenameTime("/tmp/h60_20261205_0000_fdk.nc.gz")
	if !ok || got.Format(time.RFC3339)!="2026-12-05T00:00:00Z" { t.Fatalf("got %v, %v",got,ok) }
	if _,ok:=parseH60BFilenameTime("synthetic_h60b.nc"); ok { t.Fatal("unrecognized synthetic filename unexpectedly has an observation time") }
}

func TestCoordinateAxisScaleSupportsMetresAndAngularCoordinates(t *testing.T) {
	if got,err:=coordinateAxisScale("x","m",35785831);err!=nil||got!=1 {t.Fatalf("metre scale = %v, %v",got,err)}
	if got,err:=coordinateAxisScale("x","radians",35785831);err!=nil||got!=35785831 {t.Fatalf("radian scale = %v, %v",got,err)}
	if got,err:=coordinateAxisScale("y","degrees",1000);err!=nil||math.Abs(got-1000*math.Pi/180)>1e-12 {t.Fatalf("degree scale = %v, %v",got,err)}
	if _,err:=coordinateAxisScale("x","pixels",35785831);err==nil {t.Fatal("unsupported coordinate units accepted")}
}

func TestValidateH60BFrameTimestampRequiresExactMatch(t *testing.T) {
	grid:=&H60BGrid{TimestampUTC:time.Date(2026,12,5,0,0,0,0,time.UTC)}
	if err:=validateH60BFrameTimestamp(grid,"2026-12-05T00:00:00Z");err!=nil{t.Fatal(err)}
	if err:=validateH60BFrameTimestamp(grid,"2026-12-05T00:15:00Z");err==nil{t.Fatal("mismatched frame timestamp accepted")}
	if err:=validateH60BFrameTimestamp(&H60BGrid{},"2026-12-05T00:00:00Z");err==nil{t.Fatal("source with unknown timestamp accepted")}
	if err:=validateH60BFrameTimestamp(grid,"");err!=nil{t.Fatalf("optional timestamp check failed: %v",err)}
}

func TestValidateH60BNumericGrids(t *testing.T) {
	if err:=validateH60BNumericGrids([]int16{0,10,-99},[]int16{0,100,-99},-99,-99);err!=nil{t.Fatal(err)}
	if err:=validateH60BNumericGrids([]int16{0,-1},[]int16{0,100},-99,-99);err==nil{t.Fatal("negative rainfall sample accepted")}
	if err:=validateH60BNumericGrids([]int16{0,10},[]int16{0,101},-99,-99);err==nil{t.Fatal("quality index above 100 accepted")}
	if err:=validateH60BNumericGrids([]int16{0},[]int16{0,1},-99,-99);err==nil{t.Fatal("different rr/qind shapes accepted")}
}
