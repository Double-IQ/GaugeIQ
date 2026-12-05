package main

import (
	"bytes"
	"image/png"
	"math"
	"testing"
)

func TestXYZPixelLonLat(t *testing.T) {
	lon,lat:=xyzPixelLonLat(0,0,0,127,127)
	if math.Abs(lon-(-0.703125))>1e-9 || math.Abs(lat-0.703107)>0.001 {
		t.Fatalf("unexpected z0 centre-adjacent coordinate %.9f, %.9f",lon,lat)
	}
}

func TestRainRateColourHasNoPurplePalette(t *testing.T) {
	for _,rate:=range []float64{0.2,1,2,5,10,15,40} {
		c:=rainRateColour(rate)
		if c.R==0 && c.B>0 && c.G==0 { t.Fatalf("purple-like colour for %.1f mm/h: %#v",rate,c) }
		if c.A!=255 { t.Fatalf("rain pixel should be opaque: %#v",c) }
	}
}

func TestRenderH60BXYZProducesPNG(t *testing.T) {
	rr:=[]int16{10,10,10,10}
	q:=[]int16{100,100,100,100}
	axis:=[]float64{-10000000,10000000}
	proj:=Geostationary{SemiMajorAxis:6378169,SemiMinorAxis:6356583.8,PerspectiveHeight:35785831,LongitudeOfOrigin:0,SweepAxis:"y"}
	data,err:=RenderH60BXYZ(rr,q,2,2,axis,axis,proj,0,0,0,-99,-99,50,0.1,0)
	if err!=nil { t.Fatal(err) }
	img,err:=png.Decode(bytes.NewReader(data))
	if err!=nil { t.Fatal(err) }
	if img.Bounds().Dx()!=256 || img.Bounds().Dy()!=256 { t.Fatalf("unexpected tile size %v",img.Bounds()) }
	if got:=img.At(127,127); got==nil { t.Fatal("missing centre pixel") } else if _,_,_,a:=got.RGBA(); a==0 { t.Fatal("expected native rainfall sample to produce an opaque pixel") }
}
