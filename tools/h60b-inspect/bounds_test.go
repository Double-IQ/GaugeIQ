package main

import "testing"

func TestXYZTileForLonLat(t *testing.T) {
	x,y:=xyzTileForLonLat(0,0,2)
	if x!=2 || y!=2 { t.Fatalf("got tile %d/%d; want 2/2",x,y) }
	x,y=xyzTileForLonLat(0,0,4)
	if x!=8 || y!=8 { t.Fatalf("got tile %d/%d; want 8/8",x,y) }
}

func TestProjectedSourceWindowBoundsRegionAndKeepsPadding(t *testing.T) {
	const n=3712
	x:=make([]float64,n);y:=make([]float64,n)
	for i:=0;i<n;i++ { x[i]=-5500000+float64(i)*11000000/(n-1); y[i]=5500000-float64(i)*11000000/(n-1) }
	proj:=Geostationary{SemiMajorAxis:6378169,SemiMinorAxis:6356583.8,PerspectiveHeight:35785831,LongitudeOfOrigin:0,SweepAxis:"y"}
	rs,cs,rn,cn,err:=projectedSourceWindow(proj,x,y,geographicBounds{West:11.8682,South:-41.9701,East:43.9968,North:-24.0038})
	if err!=nil { t.Fatal(err) }
	if rn>=n || cn>=n { t.Fatalf("region window was not reduced: %dx%d",rn,cn) }
	if rs<0 || cs<0 || rs+rn>n || cs+cn>n { t.Fatalf("window outside source grid: row %d+%d col %d+%d",rs,rn,cs,cn) }
	sx,sy,err:=proj.Forward(27.9325,-32.9870);if err!=nil{t.Fatal(err)}
	if _,ok:=axisFraction(x[cs:cs+cn],sx);!ok{t.Fatal("East London x coordinate excluded from region window")}
	if _,ok:=axisFraction(y[rs:rs+rn],sy);!ok{t.Fatal("East London y coordinate excluded from region window")}
}
