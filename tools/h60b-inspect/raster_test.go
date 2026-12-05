package main

import (
	"math"
	"testing"
)

func TestAxisFractionAscendingAndDescending(t *testing.T) {
	ascending := []float64{-2,-1,0,1,2}
	if got,ok:=axisFraction(ascending,0.5); !ok || math.Abs(got-2.5)>1e-12 { t.Fatalf("ascending: got %v, %v",got,ok) }
	descending := []float64{2,1,0,-1,-2}
	if got,ok:=axisFraction(descending,0.5); !ok || math.Abs(got-1.5)>1e-12 { t.Fatalf("descending: got %v, %v",got,ok) }
	if _,ok:=axisFraction(ascending,3); ok { t.Fatal("out-of-range coordinate was accepted") }
}

func TestBilinearRainRateUsesNativeValuesAndScale(t *testing.T) {
	rr := []int16{0,10,20,30}
	q := []int16{100,100,100,100}
	got,ok,err := bilinearRainRate(rr,q,2,2,0.5,0.5,-99,-99,0.1,0,50)
	if err != nil { t.Fatal(err) }
	if !ok || math.Abs(got-1.5)>1e-12 { t.Fatalf("got %v, %v; want 1.5, true",got,ok) }
}

func TestBilinearRainRateRejectsLowQualityAndMissing(t *testing.T) {
	rr := []int16{0,10,20,30}
	q := []int16{100,100,49,100}
	if _,ok,err:=bilinearRainRate(rr,q,2,2,0.5,0.5,-99,-99,0.1,0,50); err!=nil || ok { t.Fatalf("low-quality neighbour accepted: ok=%v err=%v",ok,err) }
	q[2]=100; rr[2]=-99
	if _,ok,err:=bilinearRainRate(rr,q,2,2,0.5,0.5,-99,-99,0.1,0,50); err!=nil || ok { t.Fatalf("missing neighbour accepted: ok=%v err=%v",ok,err) }
}

func TestBilinearExactPixelIgnoresZeroWeightNeighbours(t *testing.T) {
	rr:=[]int16{10,-99,-99,-99}
	q:=[]int16{100,-99,-99,-99}
	got,ok,err:=bilinearRainRate(rr,q,2,2,0,0,-99,-99,0.1,0,50)
	if err!=nil || !ok || math.Abs(got-1)>1e-12 { t.Fatalf("got %v, %v, %v; want 1, true, nil",got,ok,err) }
}

func TestValidateCoordinateAxis(t *testing.T) {
	if !validateCoordinateAxis([]float64{-2,-1,0,1,2}) { t.Fatal("ascending axis rejected") }
	if !validateCoordinateAxis([]float64{2,1,0,-1,-2}) { t.Fatal("descending axis rejected") }
	if validateCoordinateAxis([]float64{0,1,0}) { t.Fatal("non-monotonic axis accepted") }
	if validateCoordinateAxis([]float64{0,1,1}) { t.Fatal("duplicate coordinate accepted") }
}
