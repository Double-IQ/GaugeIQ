package main

import (
	"math"
	"testing"
)

func TestGeostationarySubSatellitePoint(t *testing.T) {
	g := Geostationary{SemiMajorAxis:6378169, SemiMinorAxis:6356583.8, PerspectiveHeight:35785831, LongitudeOfOrigin:0, SweepAxis:"y"}
	x,y,err := g.Forward(0,0)
	if err != nil { t.Fatal(err) }
	if math.Abs(x)>1e-8 || math.Abs(y)>1e-8 { t.Fatalf("sub-satellite point projected to %.6f, %.6f",x,y) }
	lon,lat,err := g.Inverse(x,y)
	if err != nil { t.Fatal(err) }
	if math.Abs(lon)>1e-8 || math.Abs(lat)>1e-8 { t.Fatalf("inverse sub-satellite point = %.10f, %.10f",lon,lat) }
}

func TestGeostationaryEastLondonRoundTrip(t *testing.T) {
	g := Geostationary{SemiMajorAxis:6378169, SemiMinorAxis:6356583.8, PerspectiveHeight:35785831, LongitudeOfOrigin:0, SweepAxis:"y"}
	x,y,err := g.Forward(27.9325,-32.9870)
	if err != nil { t.Fatal(err) }
	lon,lat,err := g.Inverse(x,y)
	if err != nil { t.Fatal(err) }
	if math.Abs(lon-27.9325)>1e-8 || math.Abs(lat-(-32.9870))>1e-8 {
		t.Fatalf("round trip = %.10f, %.10f; want 27.9325, -32.9870",lon,lat)
	}
}

func TestGeostationaryRejectsFarSide(t *testing.T) {
	g := Geostationary{SemiMajorAxis:6378169, SemiMinorAxis:6356583.8, PerspectiveHeight:35785831, LongitudeOfOrigin:0, SweepAxis:"y"}
	if _,_,err := g.Forward(150,0); err == nil { t.Fatal("expected far-side coordinate to be rejected") }
}

func TestGeostationaryEastLondonMatchesPROJControl(t *testing.T) {
	g:=Geostationary{SemiMajorAxis:6378169,SemiMinorAxis:6356583.8,PerspectiveHeight:35785831,LongitudeOfOrigin:0,SweepAxis:"y"}
	x,y,err:=g.Forward(27.9325,-32.9870)
	if err!=nil { t.Fatal(err) }
	// Independent pyproj/PROJ geos reference for the H SAF ellipsoid.
	if math.Abs(x-2394666.8541107667)>0.01 || math.Abs(y-(-3284058.079612376))>0.01 {
		t.Fatalf("got %.6f, %.6f; PROJ reference is 2394666.854111, -3284058.079612",x,y)
	}
	lon,lat,err:=g.Inverse(2394666.8541107667,-3284058.079612376)
	if err!=nil { t.Fatal(err) }
	if math.Abs(lon-27.9325)>1e-8 || math.Abs(lat-(-32.9870))>1e-8 {
		t.Fatalf("inverse PROJ control = %.10f, %.10f",lon,lat)
	}
}
