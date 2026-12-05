package main

import (
	"errors"
	"math"
)

// Geostationary describes the CF geostationary projection used by H SAF.
// All linear values are metres; longitude and latitude are degrees.
type Geostationary struct {
	SemiMajorAxis float64
	SemiMinorAxis float64
	PerspectiveHeight float64
	LongitudeOfOrigin float64
	SweepAxis string
}

func (g Geostationary) validate() error {
	if g.SemiMajorAxis <= 0 || g.SemiMinorAxis <= 0 || g.PerspectiveHeight <= 0 ||
		g.SemiMinorAxis > g.SemiMajorAxis || (g.SweepAxis != "x" && g.SweepAxis != "y") {
		return errors.New("invalid geostationary projection parameters")
	}
	return nil
}

// Forward projects geodetic longitude/latitude to geostationary x/y metres.
// Projection equations follow the ellipsoidal geostationary method in PROJ's MIT-licensed geos.cpp:
// https://github.com/OSGeo/PROJ/blob/master/src/projections/geos.cpp
func (g Geostationary) Forward(lonDeg, latDeg float64) (x, y float64, err error) {
	if err = g.validate(); err != nil { return }
	if math.IsNaN(lonDeg) || math.IsNaN(latDeg) || latDeg < -90 || latDeg > 90 {
		return 0, 0, errors.New("invalid geographic coordinate")
	}
	a, b := g.SemiMajorAxis, g.SemiMinorAxis
	oneES := (b*b)/(a*a)
	phi := math.Atan(oneES * math.Tan(latDeg*math.Pi/180))
	lam := (lonDeg-g.LongitudeOfOrigin)*math.Pi/180
	r := math.Sqrt(oneES) / math.Hypot(math.Sqrt(oneES)*math.Cos(phi), math.Sin(phi))
	vx := r*math.Cos(lam)*math.Cos(phi)
	vy := r*math.Sin(lam)*math.Cos(phi)
	vz := r*math.Sin(phi)
	radiusG1 := g.PerspectiveHeight/a
	radiusG := 1+radiusG1
	if (radiusG-vx)*vx-vy*vy-vz*vz/oneES < 0 {
		return 0, 0, errors.New("coordinate is outside the satellite-visible Earth disk")
	}
	tmp := radiusG-vx
	if g.SweepAxis == "x" {
		x = g.PerspectiveHeight*math.Atan(vy/math.Hypot(vz,tmp))
		y = g.PerspectiveHeight*math.Atan(vz/tmp)
	} else {
		x = g.PerspectiveHeight*math.Atan(vy/tmp)
		y = g.PerspectiveHeight*math.Atan(vz/math.Hypot(vy,tmp))
	}
	return x, y, nil
}

// Inverse converts geostationary x/y metres to geodetic longitude/latitude.
func (g Geostationary) Inverse(x, y float64) (lonDeg, latDeg float64, err error) {
	if err = g.validate(); err != nil { return }
	if math.IsNaN(x) || math.IsNaN(y) { return 0, 0, errors.New("invalid projected coordinate") }
	a, b := g.SemiMajorAxis, g.SemiMinorAxis
	oneES := (b*b)/(a*a)
	radiusP := math.Sqrt(oneES)
	radiusPInv2 := 1/oneES
	radiusG1 := g.PerspectiveHeight/a
	radiusG := 1+radiusG1
	vx := -1.0
	var vy, vz float64
	if g.SweepAxis == "x" {
		vz = math.Tan((y/a)/radiusG1)
		vy = math.Tan((x/a)/radiusG1)*math.Hypot(1,vz)
	} else {
		vy = math.Tan((x/a)/radiusG1)
		vz = math.Tan((y/a)/radiusG1)*math.Hypot(1,vy)
	}
	aa := vy*vy + (vz/radiusP)*(vz/radiusP) + vx*vx
	bb := 2*radiusG*vx
	cc := radiusG*radiusG-1
	det := bb*bb-4*aa*cc
	if det < 0 { return 0, 0, errors.New("projected coordinate is outside the satellite-visible Earth disk") }
	k := (-bb-math.Sqrt(det))/(2*aa)
	vx = radiusG+k*vx
	vy *= k
	vz *= k
	lonDeg = math.Atan2(vy,vx)*180/math.Pi+g.LongitudeOfOrigin
	latDeg = math.Atan(radiusPInv2*vz/math.Hypot(vx,vy))*180/math.Pi
	return lonDeg, latDeg, nil
}
