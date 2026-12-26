#include <netcdf.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>

static void check(int status, const char *operation) {
    if (status != NC_NOERR) {
        fprintf(stderr, "%s: %s\n", operation, nc_strerror(status));
        exit(1);
    }
}

static void add_enum_member(int ncid, nc_type type, const char *name, unsigned char value) {
    check(nc_insert_enum(ncid, type, name, &value), "nc_insert_enum");
}

int main(int argc, char **argv) {
    if (argc != 2) {
        fprintf(stderr, "Usage: create_fci_clm_fixture <output.nc>\n");
        return 2;
    }
    int ncid = -1, ydim = -1, xdim = -1;
    int cloud_var = -1, quality_var = -1, x_var = -1, y_var = -1, projection_var = -1;
    nc_type cloud_type = NC_NAT, quality_type = NC_NAT;
    check(nc_create(argv[1], NC_NETCDF4 | NC_CLOBBER, &ncid), "nc_create");
    check(nc_def_dim(ncid, "y", 2, &ydim), "define y dimension");
    check(nc_def_dim(ncid, "x", 3, &xdim), "define x dimension");

    check(nc_def_enum(ncid, NC_UBYTE, "cloud_state_t", &cloud_type), "define cloud_state enum");
    add_enum_member(ncid, cloud_type, "cloud_free", 1);
    add_enum_member(ncid, cloud_type, "cloud_contaminated", 2);
    add_enum_member(ncid, cloud_type, "cloud_opaque", 3);
    add_enum_member(ncid, cloud_type, "dust", 4);
    add_enum_member(ncid, cloud_type, "ash", 5);
    add_enum_member(ncid, cloud_type, "snow_ice", 6);
    add_enum_member(ncid, cloud_type, "undefined", 7);
    add_enum_member(ncid, cloud_type, "invalid", 8);
    add_enum_member(ncid, cloud_type, "reserved", 9);

    check(nc_def_enum(ncid, NC_UBYTE, "quality_overall_t", &quality_type), "define quality enum");
    add_enum_member(ncid, quality_type, "not_processed", 0);
    add_enum_member(ncid, quality_type, "good", 1);
    add_enum_member(ncid, quality_type, "degraded", 2);

    int dims[2] = {ydim, xdim};
    check(nc_def_var(ncid, "cloud_state", cloud_type, 2, dims, &cloud_var), "define cloud_state");
    check(nc_def_var(ncid, "quality_overall_processing", quality_type, 2, dims, &quality_var), "define quality");
    check(nc_def_var(ncid, "x", NC_DOUBLE, 1, &xdim, &x_var), "define x");
    check(nc_def_var(ncid, "y", NC_DOUBLE, 1, &ydim, &y_var), "define y");
    check(nc_def_var(ncid, "spatial_ref", NC_INT, 0, NULL, &projection_var), "define spatial_ref");

    check(nc_put_att_text(ncid, cloud_var, "long_name", 10, "Cloud Mask"), "cloud long_name");
    check(nc_put_att_text(ncid, cloud_var, "grid_mapping", strlen("spatial_ref"), "spatial_ref"), "cloud grid_mapping");
    check(nc_put_att_text(ncid, cloud_var, "flag_meanings", strlen("cloud_free cloud_contaminated cloud_opaque dust ash snow_ice undefined invalid reserved"),
        "cloud_free cloud_contaminated cloud_opaque dust ash snow_ice undefined invalid reserved"), "cloud flag_meanings");
    check(nc_put_att_text(ncid, quality_var, "long_name", strlen("Overall processing quality"), "Overall processing quality"), "quality long_name");
    check(nc_put_att_text(ncid, x_var, "standard_name", 23, "projection_x_coordinate"), "x standard_name");
    check(nc_put_att_text(ncid, x_var, "units", 1, "m"), "x units");
    check(nc_put_att_text(ncid, y_var, "standard_name", 23, "projection_y_coordinate"), "y standard_name");
    check(nc_put_att_text(ncid, y_var, "units", 1, "m"), "y units");
    check(nc_put_att_text(ncid, projection_var, "grid_mapping_name", strlen("geostationary"), "geostationary"), "projection name");
    check(nc_put_att_double(ncid, projection_var, "longitude_of_projection_origin", NC_DOUBLE, 1, (double[]){0.0}), "projection longitude");
    check(nc_put_att_double(ncid, projection_var, "perspective_point_height", NC_DOUBLE, 1, (double[]){35786400.0}), "projection height");
    check(nc_put_att_double(ncid, projection_var, "semi_major_axis", NC_DOUBLE, 1, (double[]){6378137.0}), "projection major axis");
    check(nc_put_att_double(ncid, projection_var, "semi_minor_axis", NC_DOUBLE, 1, (double[]){6356752.31414}), "projection minor axis");
    check(nc_put_att_text(ncid, projection_var, "sweep_angle_axis", 1, "y"), "projection sweep");
    check(nc_put_att_text(ncid, projection_var, "crs_wkt", strlen("PROJCRS[\"MTG FCI geostationary\"]"), "PROJCRS[\"MTG FCI geostationary\"]"), "projection WKT");
    check(nc_put_att_text(ncid, NC_GLOBAL, "Conventions", 6, "CF-1.8"), "global conventions");

    check(nc_enddef(ncid), "end define mode");
    unsigned char cloud_values[6] = {1, 2, 3, 0, 4, 9};
    unsigned char quality_values[6] = {1, 1, 1, 0, 1, 2};
    double x_values[3] = {-1000.0, 0.0, 1000.0};
    double y_values[2] = {1000.0, -1000.0};
    int projection_value = 0;
    check(nc_put_var(ncid, cloud_var, cloud_values), "write cloud_state");
    check(nc_put_var(ncid, quality_var, quality_values), "write quality");
    check(nc_put_var_double(ncid, x_var, x_values), "write x");
    check(nc_put_var_double(ncid, y_var, y_values), "write y");
    check(nc_put_var_int(ncid, projection_var, &projection_value), "write projection");
    check(nc_close(ncid), "close fixture");
    return 0;
}
