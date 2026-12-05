package main

import (
	"fmt"
	"math"
	"os"
	"path/filepath"
)

const maxXYZBatchTiles = 1000
const webMercatorMaxLatitude = 85.0511287798066

// RenderH60BBounds writes all XYZ tiles intersecting a geographic rectangle
// for each requested zoom. A single H60B grid is loaded once by the caller.
func RenderH60BBounds(grid *H60BGrid, west,south,east,north float64,minZoom,maxZoom int,outDir string,minQuality int16) (int,error) {
	if grid==nil { return 0,fmt.Errorf("H60B grid is nil") }
	if west < -180 || east > 180 || west >= east || south >= north ||
		south < -webMercatorMaxLatitude || north > webMercatorMaxLatitude {
		return 0,fmt.Errorf("invalid or non-Web-Mercator geographic bounds")
	}
	if minZoom<0 || maxZoom<minZoom || maxZoom>12 { return 0,fmt.Errorf("invalid XYZ zoom range") }
	eastInside:=math.Nextafter(east,math.Inf(-1))
	southInside:=math.Nextafter(south,math.Inf(1))
	total:=0
	for z:=minZoom;z<=maxZoom;z++ {
		x0,y1:=xyzTileForLonLat(west,southInside,z)
		x1,y0:=xyzTileForLonLat(eastInside,north,z)
		total+=(x1-x0+1)*(y1-y0+1)
	}
	if total>maxXYZBatchTiles { return 0,fmt.Errorf("requested tile batch exceeds %d tiles",maxXYZBatchTiles) }
	expectedTiles:=total
	total=0
	if err:=invalidateH60BFrameManifest(outDir);err!=nil{return 0,err}
	tilePaths:=make([]string,0,expectedTiles)
	for z:=minZoom;z<=maxZoom;z++ {
		x0,y1:=xyzTileForLonLat(west,southInside,z)
		x1,y0:=xyzTileForLonLat(eastInside,north,z)
		for y:=y0;y<=y1;y++ {
			for x:=x0;x<=x1;x++ {
				total++
				data,err:=RenderH60BXYZ(grid.RR,grid.Qind,grid.Width,grid.Height,grid.XAxis,grid.YAxis,
					grid.Projection,z,x,y,grid.MissingRR,grid.MissingQind,minQuality,grid.Scale,grid.Offset)
				if err!=nil { return 0,fmt.Errorf("render z%d/%d/%d: %w",z,x,y,err) }
				relative:=filepath.Join(fmt.Sprint(z),fmt.Sprint(x),fmt.Sprintf("%d.png",y))
				path:=filepath.Join(outDir,relative)
				if err:=os.MkdirAll(filepath.Dir(path),0755);err!=nil{return 0,err}
				if err:=os.WriteFile(path,data,0644);err!=nil{return 0,err}
				tilePaths=append(tilePaths,filepath.ToSlash(relative))
			}
		}
	}
	if err:=writeH60BFrameManifest(grid,geographicBounds{West:west,South:south,East:east,North:north},minZoom,maxZoom,minQuality,tilePaths,outDir);err!=nil{return 0,err}
	return total,nil
}

func projectedSourceWindow(projection Geostationary,xAxis,yAxis []float64,b geographicBounds)(rowStart,colStart,rowCount,colCount int,err error) {
	if b.West < -180 || b.East > 180 || b.West >= b.East || b.South >= b.North ||
		b.South < -webMercatorMaxLatitude || b.North > webMercatorMaxLatitude {
		return 0,0,0,0,fmt.Errorf("invalid geographic bounds for H60B source window")
	}
	minX,minY:=math.Inf(1),math.Inf(1)
	maxX,maxY:=math.Inf(-1),math.Inf(-1)
	const samples=64
	for i:=0;i<=samples;i++ {
		t:=float64(i)/samples
		lon:=b.West+(b.East-b.West)*t
		lat:=b.South+(b.North-b.South)*t
		edges:=[4][2]float64{{b.West,lat},{b.East,lat},{lon,b.South},{lon,b.North}}
		for _,point:=range edges {
			x,y,e:=projection.Forward(point[0],point[1])
			if e!=nil { continue }
			if x<minX {minX=x};if x>maxX {maxX=x}
			if y<minY {minY=y};if y>maxY {maxY=y}
		}
	}
	if math.IsInf(minX,1) || math.IsInf(minY,1) { return 0,0,0,0,fmt.Errorf("geographic bounds do not intersect the satellite-visible disk") }
	colA,okA:=axisFraction(xAxis,minX);colB,okB:=axisFraction(xAxis,maxX)
	rowA,okC:=axisFraction(yAxis,minY);rowB,okD:=axisFraction(yAxis,maxY)
	if !okA||!okB||!okC||!okD { return 0,0,0,0,fmt.Errorf("projected region falls outside H60B coordinate axes") }
	if colA>colB {colA,colB=colB,colA}
	if rowA>rowB {rowA,rowB=rowB,rowA}
	colStart=int(math.Floor(colA))-2
	colEnd:=int(math.Ceil(colB))+2
	rowStart=int(math.Floor(rowA))-2
	rowEnd:=int(math.Ceil(rowB))+2
	if colStart<0 {colStart=0};if rowStart<0 {rowStart=0}
	if colEnd>=len(xAxis) {colEnd=len(xAxis)-1};if rowEnd>=len(yAxis) {rowEnd=len(yAxis)-1}
	colCount,rowCount=colEnd-colStart+1,rowEnd-rowStart+1
	if colCount<2 || rowCount<2 { return 0,0,0,0,fmt.Errorf("H60B source window is too small for bilinear interpolation") }
	return rowStart,colStart,rowCount,colCount,nil
}

func xyzTileForLonLat(lon,lat float64,z int) (int,int) {
	n:=1<<z
	x:=int(math.Floor((lon+180.0)/360.0*float64(n)))
	y:=int(math.Floor((1-math.Asinh(math.Tan(lat*math.Pi/180.0))/math.Pi)/2*float64(n)))
	if x<0{x=0};if x>=n{x=n-1}
	if y<0{y=0};if y>=n{y=n-1}
	return x,y
}
