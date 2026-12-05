package main

import (
	"bytes"
	"errors"
	"image"
	"image/color"
	"image/png"
	"math"
)

const xyzTileSize = 256

// RenderH60BXYZ creates one transparent 256px Web Mercator tile from native
// H60B rr/qind values. The source grid remains numerical until final colouring.
func RenderH60BXYZ(rr, qind []int16, width, height int, xAxis, yAxis []float64, projection Geostationary, z, tileX, tileY int, missingRR, missingQind, minQuality int16, scale, offset float64) ([]byte, error) {
	if err:=projection.validate(); err!=nil { return nil,err }
	if z < 0 || z > 22 { return nil, errors.New("unsupported XYZ zoom") }
	tileCount := 1 << z
	if tileX < 0 || tileY < 0 || tileX >= tileCount || tileY >= tileCount {
		return nil, errors.New("XYZ tile coordinate outside zoom range")
	}
	if len(xAxis) != width || len(yAxis) != height {
		return nil, errors.New("coordinate axes do not match H60B raster dimensions")
	}
	img := image.NewNRGBA(image.Rect(0,0,xyzTileSize,xyzTileSize))
	for py:=0; py<xyzTileSize; py++ {
		for px:=0; px<xyzTileSize; px++ {
			lon,lat := xyzPixelLonLat(z,tileX,tileY,px,py)
			sx,sy,err := projection.Forward(lon,lat)
			if err != nil { continue }
			col,okX := axisFraction(xAxis,sx)
			row,okY := axisFraction(yAxis,sy)
			if !okX || !okY { continue }
			rate,valid,err := bilinearRainRate(rr,qind,width,height,col,row,missingRR,missingQind,scale,offset,minQuality)
			if err != nil { return nil,err }
			if !valid || rate < 0.2 { continue }
			img.SetNRGBA(px,py,rainRateColour(rate))
		}
	}
	var output bytes.Buffer
	if err:=png.Encode(&output,img); err!=nil { return nil,err }
	return output.Bytes(),nil
}

func xyzPixelLonLat(z,tileX,tileY,px,py int) (float64,float64) {
	n:=math.Exp2(float64(z))
	worldX:=(float64(tileX)+(float64(px)+0.5)/xyzTileSize)/n
	worldY:=(float64(tileY)+(float64(py)+0.5)/xyzTileSize)/n
	lon:=worldX*360-180
	mercator:=math.Pi*(1-2*worldY)
	lat:=math.Atan(math.Sinh(mercator))*180/math.Pi
	return lon,lat
}

var rainRateAnchors = [...]struct{ rate float64; c color.NRGBA }{
	{0.2,color.NRGBA{R:0,G:229,B:255,A:255}},
	{1,color.NRGBA{R:0,G:229,B:255,A:255}},
	{2,color.NRGBA{R:166,G:255,B:0,A:255}},
	{5,color.NRGBA{R:255,G:140,B:0,A:255}},
	{10,color.NRGBA{R:255,G:208,B:0,A:255}},
	{15,color.NRGBA{R:255,G:48,B:48,A:255}},
}

func rainRateColour(rate float64) color.NRGBA {
	if rate<=rainRateAnchors[0].rate { return rainRateAnchors[0].c }
	for i:=1;i<len(rainRateAnchors);i++ {
		if rate<=rainRateAnchors[i].rate {
			lo,hi:=rainRateAnchors[i-1],rainRateAnchors[i]
			t:=(rate-lo.rate)/(hi.rate-lo.rate)
			return color.NRGBA{
				R:uint8(math.Round(float64(lo.c.R)+(float64(hi.c.R)-float64(lo.c.R))*t)),
				G:uint8(math.Round(float64(lo.c.G)+(float64(hi.c.G)-float64(lo.c.G))*t)),
				B:uint8(math.Round(float64(lo.c.B)+(float64(hi.c.B)-float64(lo.c.B))*t)),
				A:255,
			}
		}
	}
	return rainRateAnchors[len(rainRateAnchors)-1].c
}
