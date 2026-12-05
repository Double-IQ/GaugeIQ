package main

import (
	"errors"
	"math"
)

// axisFraction returns the fractional array index for a coordinate on a
// monotonic 1-D coordinate axis. Ascending and descending axes are supported.
func validateCoordinateAxis(axis []float64) bool {
	if len(axis)<2 || math.IsNaN(axis[0]) || math.IsNaN(axis[len(axis)-1]) || axis[0]==axis[len(axis)-1] { return false }
	ascending:=axis[len(axis)-1]>axis[0]
	for i:=1;i<len(axis);i++ {
		if math.IsNaN(axis[i]) || (ascending && axis[i]<=axis[i-1]) || (!ascending && axis[i]>=axis[i-1]) { return false }
	}
	return true
}

func axisFraction(axis []float64, value float64) (float64, bool) {
	if len(axis) < 2 || math.IsNaN(value) { return 0, false }
	ascending := axis[len(axis)-1] > axis[0]
	if ascending {
		if value < axis[0] || value > axis[len(axis)-1] { return 0, false }
	} else {
		if value > axis[0] || value < axis[len(axis)-1] { return 0, false }
	}
	lo, hi := 0, len(axis)-1
	for hi-lo > 1 {
		mid := lo+(hi-lo)/2
		if (ascending && axis[mid] <= value) || (!ascending && axis[mid] >= value) { lo=mid } else { hi=mid }
	}
	span := axis[hi]-axis[lo]
	if span == 0 { return 0, false }
	return float64(lo)+(value-axis[lo])/span, true
}

// bilinearRainRate interpolates native H60B integer samples, never rendered
// RGB values. All four neighbours must be valid and meet the qind threshold;
// otherwise the output is no-data to avoid bleeding across invalid pixels.
func bilinearRainRate(rr, qind []int16, width, height int, col, row float64, missingRR, missingQind int16, scale, offset float64, minQuality int16) (float64, bool, error) {
	if width < 2 || height < 2 || len(rr) != width*height || len(qind) != width*height {
		return 0, false, errors.New("invalid H60B raster dimensions")
	}
	if math.IsNaN(col) || math.IsNaN(row) || col < 0 || row < 0 || col > float64(width-1) || row > float64(height-1) {
		return 0, false, nil
	}
	x0, y0 := int(math.Floor(col)), int(math.Floor(row))
	x1, y1 := x0+1, y0+1
	if x1 >= width { x1 = width-1 }
	if y1 >= height { y1 = height-1 }
	fx, fy := col-float64(x0), row-float64(y0)
	indices := [4]int{y0*width+x0, y0*width+x1, y1*width+x0, y1*width+x1}
	weights := [4]float64{(1-fx)*(1-fy), fx*(1-fy), (1-fx)*fy, fx*fy}
	var value float64
	for i, index := range indices {
		if weights[i] == 0 { continue }
		raw := rr[index]
		quality := qind[index]
		if raw == missingRR || quality == missingQind || quality < minQuality { return 0, false, nil }
		value += (float64(raw)*scale+offset)*weights[i]
	}
	return value, true, nil
}
